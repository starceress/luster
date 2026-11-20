<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable wishlist page. Renders the collective-wide fanlisting wishlist
 (not per-listing) with optional type filtering (wanted/top/granted) and
 pagination. When showing all types, entries are grouped by type with section
 headers.

 While the Wishlist add-on is switched off (Disable on the Add-ons page), this
 prints nothing. The saved wishlist stays put.
*/

declare(strict_types=1);

use Luster\Addons\Wishlist\WishlistRepo;
use Luster\Core\Pagination;
use Luster\Core\TemplateEngine;
use Luster\Core\View;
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

$_app = require $_lusterRoot . '/bootstrap.php';

// Switched off: nothing on the page. Before the session starts, so a
// switched-off wishlist doesn't start one either.
if (!$_app->isAddonInstalled('Wishlist')) {
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

$_lusterSessionError = View::startEmbedSession($_app->getSession());
if ($_lusterSessionError !== null) {
    if ($luster_return ?? false) {
        return $_lusterSessionError;
    }
    echo $_lusterSessionError;
    return;
}

// ---------------------------------------------------------------------------
// 2. Resolve parameters
// ---------------------------------------------------------------------------

$_validTypes   = ['wanted', 'top', 'granted'];
$_filterType   = (string) ($luster_wishlist_type ?? 'all');
if ($_filterType !== 'all' && !in_array($_filterType, $_validTypes, true)) {
    $_filterType = 'all';
}

// ---------------------------------------------------------------------------
// 3. Load entries (active only for public embed), paginated
// ---------------------------------------------------------------------------

$_perPage = isset($luster_per_page) ? max(1, (int) $luster_per_page) : 25;
$_page    = max(1, (int) ($_GET['page'] ?? 1));

$_repo   = new WishlistRepo($_app->getDatabase());
$_result = $_repo->paginate(
    $_filterType !== 'all' ? $_filterType : null,
    true,
    '', '',
    'sort_order', 'asc',
    $_perPage, $_page,
);
$_entries = $_result['items'];
$_total   = $_result['total'];
$_pages   = max(1, (int) ceil($_total / $_perPage));

$_baseUrl            = strtok($_SERVER['REQUEST_URI'] ?? '', '?') ?: '/';
$_siteSettings       = new SiteSettingsRepo($_app->getDatabase());
$_paginationTemplate = (string) ($_siteSettings->get('collective_pagination_template') ?? '');
$_pagination         = Pagination::render($_page, $_pages, $_baseUrl, $_paginationTemplate);

// ---------------------------------------------------------------------------
// 4. Apply wishlist_template (if set) via TemplateEngine
// ---------------------------------------------------------------------------

$_wishlistTemplateHtml = null;
$_wishlistTemplate     = $_siteSettings->get('wishlist_template');

if ($_wishlistTemplate !== null && trim($_wishlistTemplate) !== '') {
    $_wishlistTemplate = str_replace('{site_name}', htmlspecialchars((string) $_app->getConfig()->get('site_name', 'Collective'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $_wishlistTemplate);
    // "?luster_img=wishlist" instead of a direct uploads URL — keeps the real
    // Luster install path out of every <img src>. Requires the host page to
    // have the serveUploadedImage() guard next to the existing serveCss() one
    // (see Luster\Core\View::serveUploadedImage() docblock).
    $_uploadsUrl = '?luster_img=wishlist';

    $_wishlistRowFn = static function (string $inner, object $entry) use ($_uploadsUrl): string {
        $imageUrl = ($entry->image !== null && $entry->image !== '')
            ? $_uploadsUrl . '/' . $entry->image
            : '';

        return TemplateEngine::render(
            $inner,
            [
                'item_subject'     => $entry->subject,
                'item_url'         => $entry->url,
                'item_type'        => $entry->typeLabel(),
                'item_category'    => $entry->category ?? '',
                'item_description' => $entry->description ?? '',
                'item_image_url'   => $imageUrl,
            ],
            [],
            [
                'item_url'          => $entry->url !== '',
                'no_item_url'       => $entry->url === '',
                'item_category'     => ($entry->category ?? '') !== '',
                'item_description'  => $entry->description !== null && $entry->description !== '',
                'item_image'        => $imageUrl !== '',
                'type_top'          => $entry->type === 'top',
                'type_wanted'       => $entry->type === 'wanted',
                'type_granted'      => $entry->type === 'granted',
            ],
        );
    };

    // Type-scoped groups, drawn from this page's entries only — same
    // pagination caveat as the built-in grouped layout in wishlist.php.
    $_topEntries     = array_values(array_filter($_entries, static fn(object $e): bool => $e->type === 'top'));
    $_wantedEntries  = array_values(array_filter($_entries, static fn(object $e): bool => $e->type === 'wanted'));
    $_grantedEntries = array_values(array_filter($_entries, static fn(object $e): bool => $e->type === 'granted'));

    // Resolve {if_has_*} on the shell before any row HTML is substituted in
    // (loops are processed afterward), mirroring
    // ListingRowRenderer::renderTemplate()'s shell-first ordering.
    $_wishlistTemplateHtml = TemplateEngine::conditionals($_wishlistTemplate, [
        'has_top'     => $_topEntries     !== [],
        'has_wanted'  => $_wantedEntries  !== [],
        'has_granted' => $_grantedEntries !== [],
        // The template is drawn even with nothing to show, so it can say so.
        'has_items'   => $_entries !== [],
        'no_items'    => $_entries === [],
    ]);

    $_wishlistTemplateHtml = TemplateEngine::loop($_wishlistTemplateHtml, 'wishlist_item',         $_entries,        $_wishlistRowFn);
    $_wishlistTemplateHtml = TemplateEngine::loop($_wishlistTemplateHtml, 'wishlist_item_top',     $_topEntries,     $_wishlistRowFn);
    $_wishlistTemplateHtml = TemplateEngine::loop($_wishlistTemplateHtml, 'wishlist_item_wanted',  $_wantedEntries,  $_wishlistRowFn);
    $_wishlistTemplateHtml = TemplateEngine::loop($_wishlistTemplateHtml, 'wishlist_item_granted', $_grantedEntries, $_wishlistRowFn);
}

// ---------------------------------------------------------------------------
// 5. Render
// ---------------------------------------------------------------------------

$_lusterHtml = $_app->getView()->renderFragment('wishlist.php', [
    'entries'               => $_entries,
    'filter_type'           => $_filterType,
    'base_url'              => $_app->getBaseUrl(),
    'wishlist_template_html'=> $_wishlistTemplateHtml,
    'pagination'            => $_pagination,
    'page'                  => $_page,
    'pages'                 => $_pages,
    'total'                 => $_total,
]);


// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_app);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
