<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable collective statistics. Renders an HTML stats block using the
 admin-editable template (or a built-in default) AND exposes every stat as a
 $luster_* PHP variable so the host page can echo individual values wherever
 it likes. Covers owned/joined listing counts, member totals, country counts,
 growth rates, newest and random listings, and category breakdowns. Supports
 optional result caching to reduce database load on high-traffic pages.
*/

declare(strict_types=1);

use Luster\Addons\Wishlist\WishlistRepo;
use Luster\Repositories\CollectiveStatsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\DateFormatter;

// ---------------------------------------------------------------------------
// 1. Bootstrap Luster
// ---------------------------------------------------------------------------

$_lusterRoot = dirname(__DIR__, 2);

if (!is_file($_lusterRoot . '/vendor/autoload.php') || !is_file($_lusterRoot . '/config/app.php')) {
    $_lusterError = '<p class="fl-errors">Luster embed error: Luster is not installed correctly.</p>';
    if ($luster_return ?? false) {
        return $_lusterError;
    }
    echo $_lusterError;
    return;
}

defined('LUSTER_BASE') || define('LUSTER_BASE', $_lusterRoot);

/** @var \Luster\Core\Application $_lusterApp */
$_lusterApp = require $_lusterRoot . '/bootstrap.php';
$luster_attribution = \Luster\Core\View::attribution();

// ---------------------------------------------------------------------------
// 2. Parameters
// ---------------------------------------------------------------------------

$_lusterCount    = max(1, (int) ($luster_count    ?? 3));
$_lusterCacheTtl = max(0, (int) ($luster_cache_ttl ?? 0));
$_lusterCacheDir = $_lusterRoot . '/storage/cache';
$_lusterCacheFile = $_lusterCacheDir . '/collective_stats.json';

// ---------------------------------------------------------------------------
// 3. Aggregate stats (with optional file cache for scalar/category data)
// ---------------------------------------------------------------------------

$_lusterStatsRepo = new CollectiveStatsRepo(
    $_lusterApp->getDatabase(),
    $_lusterApp->getConfig()
);

$_lusterCached = null;

if ($_lusterCacheTtl > 0 && is_file($_lusterCacheFile)) {
    $mtime = filemtime($_lusterCacheFile);
    if ($mtime !== false && (time() - $mtime) < $_lusterCacheTtl) {
        $_lusterRaw = json_decode(file_get_contents($_lusterCacheFile), true);
        if (is_array($_lusterRaw)) {
            $_lusterCached = $_lusterRaw;
        }
    }
}

// Invalidate stale caches that are missing required keys.
// - 'countries_count' was added later; its absence means the count is missing.
// - 'affiliates_sitewide' and 'affiliates_total' replaced the single 'affiliates'
//   key (which was produced by a buggy all-active query). Old caches missing
//   these keys would supply the wrong number for {affiliates_sitewide}.
// - 'wishlist_granted' came with {wishlist_granted}.
if ($_lusterCached !== null && (
    !array_key_exists('countries_count', $_lusterCached) ||
    !array_key_exists('affiliates_sitewide', $_lusterCached) ||
    !array_key_exists('affiliates_total', $_lusterCached) ||
    !array_key_exists('wishlist_granted', $_lusterCached)
)) {
    $_lusterCached = null;
}

// {wishlist_granted}: the wishes marked granted that aren't hidden. Whether the
// Wishlist add-on is on is checked on every run, outside the cache: off means 0,
// with no query, whatever the cache says. A count that wasn't taken (the add-on
// was off, or its table couldn't be read) is cached as null, not 0, so it's
// counted again on the next visit with the add-on on.
$_lusterWishlistOn   = $_lusterApp->isAddonInstalled('Wishlist');
$_lusterCountGranted = static function () use ($_lusterApp): ?int {
    try {
        return (new WishlistRepo($_lusterApp->getDatabase()))->countAll('granted', true);
    } catch (\PDOException) {
        return null; // The add-on is on but its table can't be read: no count, the rest still shows.
    }
};

if ($_lusterCached !== null) {
    // Restore scalar data from cache
    $_lusterOwnedCounts         = $_lusterCached['owned_counts'];
    $_lusterJoinedCounts        = $_lusterCached['joined_counts'];
    $_lusterAffiliatesSitewide  = (int) $_lusterCached['affiliates_sitewide'];
    $_lusterAffiliatesTotal     = (int) $_lusterCached['affiliates_total'];
    $_lusterMembers             = $_lusterCached['members'];
    $_lusterGrowthRates         = $_lusterCached['growth_rates'];
    $_lusterCategories          = $_lusterCached['categories'];
    $_lusterCountriesCount      = (int) ($_lusterCached['countries_count'] ?? 0);
    $_lusterWishlistGranted     = $_lusterCached['wishlist_granted'] === null ? null : (int) $_lusterCached['wishlist_granted'];
} else {
    $_lusterOwnedCounts         = $_lusterStatsRepo->getOwnedCounts();
    $_lusterJoinedCounts        = $_lusterStatsRepo->getJoinedCounts();
    $_lusterAffiliatesSitewide  = $_lusterStatsRepo->getSitewideAffiliateCount();
    $_lusterAffiliatesTotal     = $_lusterStatsRepo->getTotalAffiliateCount();
    $_lusterMembers             = $_lusterStatsRepo->getMemberTotals();
    $_lusterGrowthRates         = $_lusterStatsRepo->getGrowthRates(
        $_lusterMembers['approved'],
        $_lusterOwnedCounts['active'],
        $_lusterJoinedCounts['active'],
    );
    $_lusterCategories          = $_lusterStatsRepo->getOwnedCategoryBreakdown();
    $_lusterCountriesCount      = $_lusterStatsRepo->getDistinctCountryCount();
    $_lusterWishlistGranted     = $_lusterWishlistOn ? $_lusterCountGranted() : null;

    // Write cache
    if ($_lusterCacheTtl > 0 && is_dir($_lusterCacheDir) && is_writable($_lusterCacheDir)) {
        file_put_contents($_lusterCacheFile, json_encode([
            'owned_counts'       => $_lusterOwnedCounts,
            'joined_counts'      => $_lusterJoinedCounts,
            'affiliates_sitewide' => $_lusterAffiliatesSitewide,
            'affiliates_total'   => $_lusterAffiliatesTotal,
            'members'            => $_lusterMembers,
            'growth_rates'       => $_lusterGrowthRates,
            'categories'         => $_lusterCategories,
            'countries_count'    => $_lusterCountriesCount,
            'wishlist_granted'   => $_lusterWishlistGranted,
        ], JSON_THROW_ON_ERROR));
    }
}

if (!$_lusterWishlistOn) {
    // Off, whatever the cache says.
    $_lusterWishlistGranted = 0;
} elseif ($_lusterWishlistGranted === null) {
    // Cached while the add-on was off (or its table couldn't be read): count now.
    // The rest of the cache stays as it is.
    $_lusterWishlistGranted = $_lusterCountGranted() ?? 0;
}

// Network counts
$_lusterOwnedNetwork  = $_lusterStatsRepo->getOwnedNetworkCounts();
$_lusterJoinedNetwork = $_lusterStatsRepo->getJoinedNetworkCounts();

// Newest/random are always fetched fresh (random must rotate; newest should reflect reality)
$_lusterOwnedNewest  = $_lusterStatsRepo->getNewestOwned($_lusterCount);
$_lusterJoinedNewest = $_lusterStatsRepo->getNewestJoined($_lusterCount);
$_lusterOwnedRandom  = $_lusterStatsRepo->getRandomOwned();
$_lusterJoinedRandom = $_lusterStatsRepo->getRandomJoined();
$_lusterLastOwnedOpened = $_lusterStatsRepo->getLastOwnedOpenedDate();
try {
    $_lusterJoinedCats = (new \Luster\Repositories\JoinedListingRepo($_lusterApp->getDatabase()))->getCategories(true);
} catch (\Throwable) {
    $_lusterJoinedCats = [];
}

// ---------------------------------------------------------------------------
// 4. Expose public variables
// ---------------------------------------------------------------------------

// Counts
$luster_owned               = $_lusterOwnedCounts['total'];
$luster_owned_active        = $_lusterOwnedCounts['active'];
$luster_owned_upcoming      = $_lusterOwnedCounts['upcoming'];
$luster_owned_pending       = $_lusterOwnedCounts['trouble'];

$luster_joined              = $_lusterJoinedCounts['total'];
$luster_joined_active       = $_lusterJoinedCounts['active'];
$luster_joined_approved     = (int) ($_lusterJoinedCounts['approved'] ?? 0);
$luster_joined_upcoming     = $_lusterJoinedCounts['upcoming'];
$luster_joined_pending      = $_lusterJoinedCounts['pending'];

$luster_affiliates          = $_lusterAffiliatesSitewide; // backward compat: site-wide only
$luster_affiliates_sitewide = $_lusterAffiliatesSitewide;
$luster_affiliates_total    = $_lusterAffiliatesTotal;
$luster_members_approved    = $_lusterMembers['approved'];
$luster_members_pending     = $_lusterMembers['pending'];
$luster_members_total       = $_lusterMembers['total'];

// Growth rates
$luster_owned_growth_rate   = $_lusterGrowthRates['owned_per_year'];
$luster_joined_growth_rate  = $_lusterGrowthRates['joined_per_year'];
$luster_members_growth_rate = $_lusterGrowthRates['members_per_day'];

// Object arrays
$luster_owned_newest        = $_lusterOwnedNewest;
$luster_owned_random        = $_lusterOwnedRandom;
$luster_joined_newest       = $_lusterJoinedNewest;
$luster_joined_random       = $_lusterJoinedRandom;

// Category breakdown
$luster_categories          = $_lusterCategories;
$luster_joined_categories   = $_lusterJoinedCats;
$luster_joined_total_cats   = count($_lusterJoinedCats);

// Network counts
$luster_owned_tfl_count     = $_lusterOwnedNetwork['tfl'];
$luster_owned_tafl_count    = $_lusterOwnedNetwork['tafl'];
$luster_joined_tfl_count    = $_lusterJoinedNetwork['tfl'];
$luster_joined_tafl_count   = $_lusterJoinedNetwork['tafl'];

// Countries across all listings (distinct, case-insensitive)
$luster_countries_count     = $_lusterCountriesCount;

// Granted wishes on the wishlist that aren't hidden; 0 while the add-on is off
$luster_wishlist_granted    = $_lusterWishlistGranted;

// Last collective update — date the most recently added owned listing was opened
$luster_collective_last_updated = $_lusterLastOwnedOpened !== null
    ? DateFormatter::format($_lusterLastOwnedOpened)
    : 'Never';

$luster_total_cats          = count($_lusterCategories);

// Enthusiast-compatible unprefixed aliases
$total_cats                     = $luster_total_cats;
$owned                          = $luster_owned;
$owned_current                  = $luster_owned_active;
$owned_upcoming                 = $luster_owned_upcoming;
$owned_pending                  = $luster_owned_pending;
$joined                         = $luster_joined;
$joined_current                 = $luster_joined_active;
$joined_approved                = $luster_joined_approved;
$joined_upcoming                = $luster_joined_upcoming;
$joined_pending                 = $luster_joined_pending;
$affiliates_collective          = $luster_affiliates;
$collective_affiliates          = $luster_affiliates;
$collective_total_fans_approved = $luster_members_approved;
$collective_total_fans_pending  = $luster_members_pending;
$collective_total_fans          = $luster_members_total;
$collective_categories          = $luster_total_cats;
$countries_count                = $luster_countries_count;
$collective_last_updated        = $luster_collective_last_updated;
$owned_growth_rate              = $luster_owned_growth_rate;
$joined_growth_rate             = $luster_joined_growth_rate;
$collective_fans_growth_rate    = $luster_members_growth_rate;

// ---------------------------------------------------------------------------
// 5. Render HTML block
// ---------------------------------------------------------------------------

$_lusterSiteRepo       = new SiteSettingsRepo($_lusterApp->getDatabase());
$_lusterCStatsTemplate = $_lusterSiteRepo->get('collective_stats_template');
if ($_lusterCStatsTemplate !== null && trim($_lusterCStatsTemplate) === '') {
    $_lusterCStatsTemplate = null;
}

$_lusterE = static fn(string $v): string =>
    htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if ($_lusterCStatsTemplate !== null) {
    // Admin-defined template — token substitution
    $_lusterCStatsTemplate = (string) preg_replace(
        '/\{if_countries\}(.*?)\{\/if_countries\}/s',
        $_lusterCountriesCount > 0 ? '$1' : '',
        $_lusterCStatsTemplate,
    );
    $_lusterCStatsTemplate = (string) preg_replace(
        '/\{if_pending\}(.*?)\{\/if_pending\}/s',
        $luster_members_pending > 0 ? '$1' : '',
        $_lusterCStatsTemplate,
    );
    $_lusterCStatsTemplate = (string) preg_replace(
        '/\{if_owned_upcoming\}(.*?)\{\/if_owned_upcoming\}/s',
        $luster_owned_upcoming > 0 ? '$1' : '',
        $_lusterCStatsTemplate,
    );
    $_lusterCStatsTemplate = (string) preg_replace(
        '/\{if_owned_pending\}(.*?)\{\/if_owned_pending\}/s',
        $luster_owned_pending > 0 ? '$1' : '',
        $_lusterCStatsTemplate,
    );
    $_lusterCStatsTemplate = (string) preg_replace(
        '/\{if_affiliates_sitewide\}(.*?)\{\/if_affiliates_sitewide\}/s',
        $luster_affiliates_sitewide > 0 ? '$1' : '',
        $_lusterCStatsTemplate,
    );
    $_lusterCStatsTemplate = (string) preg_replace(
        '/\{if_affiliates_total\}(.*?)\{\/if_affiliates_total\}/s',
        $luster_affiliates_total > 0 ? '$1' : '',
        $_lusterCStatsTemplate,
    );
    $_lusterCStatsTemplate = (string) preg_replace(
        '/\{if_wishlist_granted\}(.*?)\{\/if_wishlist_granted\}/s',
        $luster_wishlist_granted > 0 ? '$1' : '',
        $_lusterCStatsTemplate,
    );

    // Settings > General: Website Name, Website Public URL, Display Name. The
    // {if_site_name} block shows when a Website Name is saved.
    $_lusterConfig   = $_lusterApp->getConfig();
    $_lusterSiteName = (string) $_lusterConfig->get('site_name', 'Collective');
    $_lusterCStatsTemplate = (string) preg_replace(
        '/\{if_site_name\}(.*?)\{\/if_site_name\}/s',
        (string) $_lusterConfig->get('site_name', '') !== '' ? '$1' : '',
        $_lusterCStatsTemplate,
    );

    // strtr() fills every token in one pass, so text a token brings in (the site
    // or owner's name, a listing's title) is never read again as another token.
    $_lusterHtml = strtr($_lusterCStatsTemplate, [
        '{site_name}'               => $_lusterE($_lusterSiteName),
        '{site_url}'                => $_lusterE((string) $_lusterConfig->get('site_url', '')),
        '{owner_name}'              => $_lusterE((string) $_lusterConfig->get('owner_name', '')),
        '{owned_active}'            => (string) $luster_owned_active,
        '{owned_upcoming}'          => (string) $luster_owned_upcoming,
        '{owned_pending}'           => (string) $luster_owned_pending,
        '{owned_tfl_count}'         => (string) $luster_owned_tfl_count,
        '{owned_tafl_count}'        => (string) $luster_owned_tafl_count,
        '{joined_active}'           => (string) $luster_joined_active,
        '{joined_pending}'          => (string) $luster_joined_pending,
        '{joined_tfl_count}'        => (string) $luster_joined_tfl_count,
        '{joined_tafl_count}'       => (string) $luster_joined_tafl_count,
        '{members_total}'           => (string) $luster_members_total,
        '{members_approved}'        => (string) $luster_members_approved,
        '{members_pending}'         => (string) $luster_members_pending,
        '{countries_count}'         => (string) $_lusterCountriesCount,
        '{wishlist_granted}'        => (string) $luster_wishlist_granted,
        '{owned_newest_title}'      => $_lusterE(!empty($_lusterOwnedNewest) ? $_lusterOwnedNewest[0]->title   : ''),
        '{owned_newest_subject}'    => $_lusterE(!empty($_lusterOwnedNewest) ? $_lusterOwnedNewest[0]->subject : ''),
        '{owned_newest_url}'        => $_lusterE(!empty($_lusterOwnedNewest) ? $_lusterOwnedNewest[0]->url     : ''),
        '{owned_random_title}'      => $_lusterE($_lusterOwnedRandom !== null ? $_lusterOwnedRandom->title   : ''),
        '{owned_random_subject}'    => $_lusterE($_lusterOwnedRandom !== null ? $_lusterOwnedRandom->subject : ''),
        '{owned_random_url}'        => $_lusterE($_lusterOwnedRandom !== null ? $_lusterOwnedRandom->url     : ''),
        '{collective_last_updated}' => $_lusterE($luster_collective_last_updated),
        '{joined_total_cats}'       => (string) $luster_joined_total_cats,
        '{affiliates}'              => (string) $luster_affiliates,
        '{affiliates_sitewide}'     => (string) $luster_affiliates_sitewide,
        '{affiliates_total}'        => (string) $luster_affiliates_total,
        '{tfl_url}'                 => 'https://thefanlistings.org/',
        '{tafl_url}'                => 'https://www.animefanlistings.com/',
    ]);
} else {
    // Built-in default layout
    ob_start();
    ?>
<h2 class="fl-heading">Statistics</h2>
<div class="fl-cstats">
  <dl class="fl-cstats-grid">
    <dt>Owned listings</dt>
    <dd><?= $luster_owned_active ?> open<?= $luster_owned_upcoming > 0 ? ', ' . $luster_owned_upcoming . ' upcoming' : '' ?></dd>

    <dt>Joined listings</dt>
    <dd><?= $luster_joined_active ?><?= $luster_joined_pending > 0 ? ', ' . $luster_joined_pending . ' pending' : '' ?></dd>

    <dt>Total members</dt>
    <dd><?= $luster_members_approved ?> approved<?= $luster_members_pending > 0 ? ', ' . $luster_members_pending . ' pending' : '' ?></dd>

    <dt>Member growth</dt>
    <dd><?= $_lusterE($luster_members_growth_rate) ?> per day</dd>

    <dt>Collective last updated</dt>
    <dd><?= $_lusterE($luster_collective_last_updated) ?></dd>
  </dl>

  <?php if (!empty($_lusterOwnedNewest)): ?>
  <div class="fl-cstats-newest">
    <h3 class="fl-cstats-heading">Newest Listings</h3>
    <ul>
      <?php foreach ($_lusterOwnedNewest as $_lusterListing): ?>
      <li>
        <a href="<?= $_lusterE($_lusterListing->url) ?>"><?= $_lusterE($_lusterListing->title) ?></a>
        <?php if ($_lusterListing->subject !== ''): ?>
          <span class="fl-muted">&mdash; <?= $_lusterE($_lusterListing->subject) ?></span>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>

  <?php if ($_lusterOwnedRandom !== null): ?>
  <div class="fl-cstats-random">
    <h3 class="fl-cstats-heading">Featured Listing</h3>
    <p>
      <a href="<?= $_lusterE($_lusterOwnedRandom->url) ?>"><?= $_lusterE($_lusterOwnedRandom->title) ?></a>
      <?php if ($_lusterOwnedRandom->subject !== ''): ?>
        <span class="fl-muted">&mdash; <?= $_lusterE($_lusterOwnedRandom->subject) ?></span>
      <?php endif; ?>
    </p>
  </div>
  <?php endif; ?>

  <?php if (!empty($_lusterCategories)): ?>
  <div class="fl-cstats-categories">
    <h3 class="fl-cstats-heading">Categories</h3>
    <ul>
      <?php foreach ($_lusterCategories as $_lusterCat): ?>
        <?php if ($_lusterCat['count'] > 0): ?>
        <li><?= $_lusterE($_lusterCat['name']) ?> (<?= (int) $_lusterCat['count'] ?>)</li>
        <?php endif; ?>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>
</div>
    <?php
    $_lusterHtml = ob_get_clean();
}


$_lusterHtml .= $luster_attribution;

// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
