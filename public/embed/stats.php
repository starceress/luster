<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable statistics block for a single fanlisting. Renders the stats
 snippet using the admin-editable template stored in the database, with
 {token} placeholders replaced by live data (member counts, newest members,
 growth rate, network approval status, etc.). The output is identical to the
 built-in GET /stats route but available as a server-side PHP include.
*/

declare(strict_types=1);

use Luster\Repositories\AffiliateRepo;
use Luster\Repositories\CategoryRepo;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\MemberRepo;
use Luster\Repositories\PreviousOwnersRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ApprovedByLink;
use Luster\Support\DateFormatter;
use Luster\Support\ListingTemplateResolver;
use Luster\Support\MemberStorageUnavailable;
use Luster\Support\PageData;
use Luster\Support\PreviousOwnersRenderer;

// ---------------------------------------------------------------------------
// 0. Variables for the host page
// ---------------------------------------------------------------------------
// Every token has a PHP twin: $luster_ + the token's name, already escaped, so
// the page can print it as it is. They're set here first, so a page never gets
// an "Undefined variable" warning, even when this embed stops early.
//
// The site and listing ones only become '' when the page doesn't have them yet.
// A stats box that shows nothing leaves the page's own (from page-data.php, say)
// alone; one that finds an open listing fills them with that listing.
$luster_site_name                ??= '';
$luster_site_url                 ??= '';
$luster_owner_name               ??= '';
$luster_listing_title            ??= '';
$luster_page_title               ??= '';
$luster_listing_subject          ??= '';
$luster_listing_subject_or_title ??= '';
$luster_listing_url              ??= '';
$luster_listing_description      ??= '';
$luster_description              ??= '';
$luster_meta_description         ??= '';
$luster_stat_opened              ??= '';
$luster_listing_image_url        ??= '';
$luster_listing_status           ??= '';

// The stats ones are blank at the start of every run, so a box that shows
// nothing never leaves an earlier box's numbers behind. $_lusterStatsListingId
// says which listing they're for (0: none), so page-data.php can tell when the
// page has moved on to another listing and blank them.
$_lusterStatsListingId   = 0;
$luster_stat_approved    = '';
$luster_stat_pending     = '';
$luster_stat_total       = '';
$luster_stat_countries   = '';
$luster_stat_affiliates  = '';
$luster_stat_updated     = '';
$luster_stat_newmembers  = '';
$luster_stat_growth      = '';
$luster_stat_growth_rate = '';
$luster_approved_by      = '';
$luster_approved_by_link = '';
$luster_network_name     = '';
$luster_approval_url     = '';
$luster_tfl_url          = '';
$luster_tafl_url         = '';

// ---------------------------------------------------------------------------
// 1. Validate the required variable
// ---------------------------------------------------------------------------

$_lusterListingId = (int) ($luster_fanlisting_id ?? 0);

if ($_lusterListingId === 0) {
    $_lusterHtml = '<p class="fl-errors">Luster embed error: <code>$luster_fanlisting_id</code> is not set.</p>';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

// ---------------------------------------------------------------------------
// 2. Bootstrap Luster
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
$luster_attribution = \Luster\Core\View::attribution();

// ---------------------------------------------------------------------------
// 3. Load fanlisting
// ---------------------------------------------------------------------------

$_lusterListingRepo = new ListingRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
$_lusterListing     = $_lusterListingRepo->getById($_lusterListingId);

// Archiving (Closed/Adopted Out) sets upcoming=false, trouble=true to reuse
// the legacy Enthusiast "inactive" representation (see ListingLifecycleService).
// This bail-out predates that reuse and would otherwise blank the Stats
// embed — including the Previous Owners tokens, whose main use case IS a
// Closed/Adopted Out listing — for every archived listing. Only bail on
// "trouble" when the listing isn't lifecycle-archived; "upcoming" still
// means what it always did (not open yet, no stats to show).
$_lusterLifecycle  = (new ListingLifecycleRepo($_lusterApp->getDatabase()))->getByListingId($_lusterListingId);
$_lusterIsArchived = $_lusterLifecycle !== null;

if ($_lusterListing === null || $_lusterListing->upcoming || ($_lusterListing->trouble && !$_lusterIsArchived)) {
    $_lusterHtml = '<!-- Luster: stats not available for listing #' . $_lusterListingId . ' -->';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

// ---------------------------------------------------------------------------
// 4. Load settings + gather stats
// ---------------------------------------------------------------------------

$_lusterSettingsRepo    = new ListingSettingsRepo($_lusterApp->getDatabase());
$_lusterSiteSettingsRepo = new SiteSettingsRepo($_lusterApp->getDatabase());

$_lusterNewestLimit = (static function (?int $pl, ?string $gl): int {
    if ($pl !== null) return $pl;
    if ($gl !== null && $gl !== '' && ctype_digit($gl)) return (int) $gl;
    return 0; // Show all — the built-in default when nothing is configured anywhere
})(
    $_lusterSettingsRepo->getStatNewmembersLimit($_lusterListingId),
    $_lusterSiteSettingsRepo->get('stat_newmembers_limit'),
);

// The listing and site variables for the host page (section 0), all escaped. Set
// before the member counts, from the listing alone, so they're there (and this
// listing's, not an earlier embed's) even when there are no members to count.
// PageData builds them, the same way page-data.php does; the reads here stay
// forgiving: a description or picture that can't be read is just left out.
try {
    $_lusterImage = (string) $_lusterSettingsRepo->getImage($_lusterListingId);
} catch (\PDOException) {
    $_lusterImage = '';
}
$_lusterDateFmt       = (string) ($luster_date_format ?? '');
$_lusterListingValues = PageData::listingValues(
    $_lusterListing,
    $_lusterSettingsRepo->getDescription($_lusterListingId),
    $_lusterImage,
    $_lusterLifecycle['lifecycle_status'] ?? null,
    $_lusterDateFmt,
    $_lusterSettingsRepo->getPublicListingType($_lusterListing),
);
$luster_listing_title            = $_lusterListingValues['luster_listing_title'];
$luster_page_title               = $_lusterListingValues['luster_page_title'];
$luster_listing_subject          = $_lusterListingValues['luster_listing_subject'];
$luster_listing_subject_or_title = $_lusterListingValues['luster_listing_subject_or_title'];
$luster_listing_url              = $_lusterListingValues['luster_listing_url'];
$luster_listing_description      = $_lusterListingValues['luster_listing_description'];
$luster_description              = $_lusterListingValues['luster_description'];
$luster_meta_description         = $_lusterListingValues['luster_meta_description'];
$luster_stat_opened              = $_lusterListingValues['luster_stat_opened'];
$luster_listing_image_url        = $_lusterListingValues['luster_listing_image_url'];
$luster_listing_status           = $_lusterListingValues['luster_listing_status'];

// {site_name} / {site_url} / {owner_name}: Settings > General (Website Name,
// Website Public URL, Display Name), the same values the emails use.
$_lusterConfig     = $_lusterApp->getConfig();
$_lusterSiteName   = (string) $_lusterConfig->get('site_name', '');
$_lusterSiteValues = PageData::siteValues($_lusterConfig);
$luster_site_name  = $_lusterSiteValues['luster_site_name'];
$luster_site_url   = $_lusterSiteValues['luster_site_url'];
$luster_owner_name = $_lusterSiteValues['luster_owner_name'];

$_lusterMemberRepo = new MemberRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
$_lusterPrefix     = $_lusterListing->dbprefix;

// A listing with no member table has nothing to count. Said plainly, with nothing
// logged, because the owner sees it on their own pages.
if (!$_lusterMemberRepo->hasTable($_lusterPrefix)) {
    $_lusterHtml = '<p class="fl-empty">' . htmlspecialchars(MemberStorageUnavailable::MEMBERS_MESSAGE, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

$_lusterApproved   = $_lusterMemberRepo->countApproved($_lusterPrefix);
$_lusterPending    = $_lusterMemberRepo->countPending($_lusterPrefix);
$_lusterCountries  = $_lusterMemberRepo->countUniqueCountries($_lusterPrefix);
$_lusterNewest     = $_lusterMemberRepo->getNewestMembers($_lusterPrefix, $_lusterNewestLimit);
$_lusterMemberDate = $_lusterMemberRepo->getMostRecentApprovedDate($_lusterPrefix);

// This listing's own affiliates that its Affiliates page shows (not site-wide ones).
$_lusterAffiliates = (new AffiliateRepo($_lusterApp->getDatabase()))->countActiveByListing($_lusterListingId);

// ---------------------------------------------------------------------------
// 5. Load template from DB (falls back to default)
// ---------------------------------------------------------------------------

$_lusterTemplates    = $_lusterSettingsRepo->getTemplates($_lusterListingId);

// Last Updated — from lstr_fanlisting_settings.last_updated (admin-controlled)
$_lusterAdminDate = $_lusterSettingsRepo->getLastUpdated($_lusterListingId);

$_lusterGlobalTpls   = $_lusterSiteSettingsRepo->getGlobalTemplates();
$_lusterStatResolved = ListingTemplateResolver::resolve(
    $_lusterTemplates['stats_template'] ?? null,
    $_lusterGlobalTpls['listing_default_stats_template'] ?? null,
    ListingSettingsRepo::defaultStatsTemplate(),
);
$_lusterTemplate     = $_lusterStatResolved['value'];

// Allow an inline override set before require (e.g. from the customizer-generated code).
if (isset($luster_stats_template) && trim((string) $luster_stats_template) !== '') {
    $_lusterTemplate = (string) $luster_stats_template;
}

// Previous Owners — shield the previous-owner tokens before any stats
// substitution runs, so block bodies (and any normal stats tokens a site
// owner nested inside {if_previous_owners}/{each_previous_owner}) stay live
// for the stats pass below. See PreviousOwnersRenderer's docblock for why
// this can't be a single before-or-after pass. resolve() runs at the very
// end of this file, after every other token substitution has completed.
$_lusterPreviousOwners = (new PreviousOwnersRepo($_lusterApp->getDatabase()))->getForListing($_lusterListingId);
$_lusterTemplate       = PreviousOwnersRenderer::shield($_lusterTemplate);

// ---------------------------------------------------------------------------
// 6. Format dates
// ---------------------------------------------------------------------------

// The opening date is worked out with the listing variables, in section 4.
$_lusterUpdatedDate = DateFormatter::mostRecent($_lusterMemberDate, $_lusterAdminDate);
$_lusterUpdated     = $_lusterUpdatedDate !== null
    ? ($_lusterDateFmt !== '' ? DateFormatter::formatWith($_lusterUpdatedDate, $_lusterDateFmt) : DateFormatter::format($_lusterUpdatedDate))
    : 'N/A';

// ---------------------------------------------------------------------------
// 7. Build token values
// ---------------------------------------------------------------------------

$_lusterNewMembers = (static function (array $members, int $totalApproved, int $limit): string {
    if ($members === []) {
        return '';
    }

    $formatted = array_map(static function (array $m): string {
        $name = htmlspecialchars($m['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($m['url'] !== '') {
            $url = htmlspecialchars($m['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return '<a href="' . $url . '">' . $name . '</a>';
        }
        return $name;
    }, $members);

    // "and more…" only makes sense in Truncate mode — "Show all" already shows
    // every member matching its own criteria (most recent join date), so there's
    // nothing being cut off within that group.
    $hasMore = $limit > 0 && $totalApproved > count($members);

    if ($hasMore) {
        return implode(', ', $formatted) . ', and more&hellip;';
    }

    return match (count($formatted)) {
        1       => $formatted[0],
        2       => $formatted[0] . ' and ' . $formatted[1],
        default => implode(', ', array_slice($formatted, 0, -1)) . ', and ' . end($formatted),
    };
})($_lusterNewest, $_lusterApproved, $_lusterNewestLimit);

$_lusterGrowth = '0.00';
if ($_lusterListing->joined !== null) {
    $_lusterOpenedTs = strtotime($_lusterListing->joined);
    if ($_lusterOpenedTs !== false) {
        $_lusterDays   = max(1, (int) round((time() - $_lusterOpenedTs) / 86400));
        $_lusterGrowth = number_format($_lusterApproved / $_lusterDays, 2);
    }
}

// ---------------------------------------------------------------------------
// 8. Replace tokens and output
// ---------------------------------------------------------------------------

$_lusterApprovedBy   = $_lusterSettingsRepo->getApprovedBy($_lusterListingId);
$_lusterApprovalUrl  = $_lusterSettingsRepo->getApprovalUrl($_lusterListingId) ?? '';
$_lusterNetwork      = strtoupper($_lusterApprovedBy);

// {if_tfl} / {if_tafl} / {network_name}: independent of {if_approved_by} /
// {approved_by} — derived from ANY category assigned from that network
// (Network & Category on the edit form), not from "Approved By". A listing
// can be filed under a TFL category without yet being marked officially
// approved, and (unlike "Approved By", a single dropdown) can carry
// categories from both networks at once — e.g. TFL Animation + TFL Movies
// still counts as TFL once, and TFL Animation + TAFL Series counts as both.
// Nest {if_tfl}/{if_tafl} inside {if_approved_by} to require both.
$_lusterCategoryRepo    = new CategoryRepo($_lusterApp->getDatabase());
$_lusterHasTflCategory  = false;
$_lusterHasTaflCategory = false;
foreach ($_lusterListingRepo->getCategoryIdsForListing($_lusterListingId) as $_lusterCatId) {
    $_lusterCat = $_lusterCategoryRepo->getById($_lusterCatId);
    if ($_lusterCat === null) {
        continue;
    }
    if ($_lusterCat->source === 'tfl')  { $_lusterHasTflCategory  = true; }
    if ($_lusterCat->source === 'tafl') { $_lusterHasTaflCategory = true; }
}

$_lusterNetworkNames = [];
if ($_lusterHasTflCategory)  { $_lusterNetworkNames[] = 'The Fanlistings Network'; }
if ($_lusterHasTaflCategory) { $_lusterNetworkNames[] = 'The Anime Fanlistings Network'; }
$_lusterNetworkName = implode(' & ', $_lusterNetworkNames);

// {tfl_url} / {tafl_url}: use the per-listing approval URL when set,
// otherwise fall back to the network's home page.
$_lusterTflUrl  = ($_lusterApprovedBy === 'tfl'  && $_lusterApprovalUrl !== '') ? $_lusterApprovalUrl : 'https://thefanlistings.org/';
$_lusterTaflUrl = ($_lusterApprovedBy === 'tafl' && $_lusterApprovalUrl !== '') ? $_lusterApprovalUrl : 'https://www.animefanlistings.com/';

// The stats variables for the host page (section 0). Each one is exactly what its
// token prints, so the token map below is built from them. Counts are whole numbers.
$_lusterStatsListingId   = $_lusterListingId;
$luster_stat_approved    = $_lusterApproved;
$luster_stat_pending     = $_lusterPending;
$luster_stat_total       = $_lusterApproved + $_lusterPending;
$luster_stat_countries   = $_lusterCountries;
$luster_stat_affiliates  = $_lusterAffiliates;
$luster_stat_updated     = htmlspecialchars($_lusterUpdated, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$luster_stat_newmembers  = $_lusterNewMembers; // HTML: names, linked to their sites
$luster_stat_growth      = $_lusterGrowth . ' members/day';
$luster_stat_growth_rate = $_lusterGrowth;
$luster_approved_by      = htmlspecialchars($_lusterNetwork, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$luster_approved_by_link = ApprovedByLink::html($_lusterApprovedBy, $_lusterApprovalUrl); // HTML: a link
$luster_network_name     = htmlspecialchars($_lusterNetworkName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$luster_approval_url     = htmlspecialchars($_lusterApprovalUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$luster_tfl_url          = htmlspecialchars($_lusterTflUrl,      ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$luster_tafl_url         = htmlspecialchars($_lusterTaflUrl,     ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

// Conditional blocks — must run before the tokens are filled in
$_lusterConditions = [
    'listing_description' => $luster_description !== '',
    'stat_updated'        => $_lusterUpdatedDate !== null,
    'stat_opened'         => $_lusterListing->joined !== null,
    'stat_newmembers'     => $_lusterNewMembers !== '',
    'stat_affiliates'     => $_lusterAffiliates > 0,
    'site_name'           => $_lusterSiteName !== '',
];
foreach ($_lusterConditions as $_lusterCondition => $_lusterShown) {
    $_lusterTemplate = (string) preg_replace(
        '/\{if_' . $_lusterCondition . '\}(.*?)\{\/if_' . $_lusterCondition . '\}/s',
        $_lusterShown ? '$1' : '',
        $_lusterTemplate,
    );
}
$_lusterTemplate = (string) preg_replace(
    '/\{if_approved_by\}(.*?)\{\/if_approved_by\}/s',
    $_lusterApprovedBy !== '' ? '$1' : '',
    $_lusterTemplate,
);
$_lusterTemplate = (string) preg_replace(
    '/\{if_tfl\}(.*?)\{\/if_tfl\}/s',
    $_lusterHasTflCategory ? '$1' : '',
    $_lusterTemplate,
);
$_lusterTemplate = (string) preg_replace(
    '/\{if_tafl\}(.*?)\{\/if_tafl\}/s',
    $_lusterHasTaflCategory ? '$1' : '',
    $_lusterTemplate,
);
$_lusterTemplate = (string) preg_replace(
    '/\{if_stat_pending\}(.*?)\{\/if_stat_pending\}/s',
    $_lusterPending > 0 ? '$1' : '',
    $_lusterTemplate,
);

// strtr() fills every token in one pass, so text a token brings in (a title, a
// description, the owner's name) is never read again as another token.
$_lusterHtml = strtr($_lusterTemplate, [
    '{stat_opened}'              => $luster_stat_opened,
    '{stat_updated}'             => $luster_stat_updated,
    '{stat_approved}'            => (string) $luster_stat_approved,
    '{stat_pending}'             => (string) $luster_stat_pending,
    '{stat_total}'               => (string) $luster_stat_total,
    '{stat_countries}'           => (string) $luster_stat_countries,
    '{stat_affiliates}'          => (string) $luster_stat_affiliates,
    '{stat_newmembers}'          => $luster_stat_newmembers,
    '{stat_growth}'              => $luster_stat_growth,
    '{stat_growth_rate}'         => $luster_stat_growth_rate,
    '{listing_title}'            => $luster_listing_title,
    '{listing_subject}'          => $luster_listing_subject,
    '{listing_subject_or_title}' => $luster_listing_subject_or_title,
    '{listing_url}'              => $luster_listing_url,
    '{listing_description}'      => $luster_listing_description,
    '{approved_by}'              => $luster_approved_by,
    '{approved_by_link}'         => $luster_approved_by_link,
    '{network_name}'             => $luster_network_name,
    '{tfl_url}'                  => $luster_tfl_url,
    '{tafl_url}'                 => $luster_tafl_url,
    '{approval_url}'             => $luster_approval_url,
    '{site_name}'                => $luster_site_name,
    '{site_url}'                 => $luster_site_url,
    '{owner_name}'               => $luster_owner_name,
]);

// Previous Owners — the true final step, after every other stats token
// substitution above has completed. See the shield() call in section 5.
$_lusterHtml = PreviousOwnersRenderer::resolve($_lusterHtml, $_lusterPreviousOwners);

$_lusterHtml .= $luster_attribution;

// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
