<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Page data for a site's own header: loads a listing's and the site's details
 into $luster_ variables the page prints with its own PHP, and prints nothing
 itself. Put it right after the setup line, before <!DOCTYPE html>:

   <?php
   $luster_fanlisting_id = 11;
   require LUSTER_EMBED . '/page-data.php';
   ?>
   <title><?= $luster_listing_title ?></title>

 Without $luster_fanlisting_id it loads only the site's details (a collective's
 main pages). Every value is already escaped, the same as its stats token, so it
 prints as it is.

 It never stops or spoils the page. When the listing can't be read, its
 values are blank (the site's stay when they loaded). A PHP warning is
 logged instead of shown, and the values still load. Both go to the PHP
 error log. It starts no session, makes no form and
 leaves the "Powered by Luster" line and the visitor check to the embeds that
 print. Including it again with another ID switches the listing.
*/

declare(strict_types=1);

use Luster\Support\PageData;

$_lusterPageDataId = (int) ($luster_fanlisting_id ?? 0);

// Every variable is set, blank, before anything can go wrong, so the page never
// gets an "Undefined variable" warning.
$luster_site_name                = '';
$luster_site_url                 = '';
$luster_owner_name               = '';
$luster_listing_title            = '';
$luster_page_title               = '';
$luster_listing_subject          = '';
$luster_listing_subject_or_title = '';
$luster_listing_url              = '';
$luster_listing_description      = '';
$luster_description              = '';
$luster_meta_description         = '';
$luster_stat_opened              = '';
$luster_listing_image_url        = '';
$luster_listing_status           = '';

$_lusterPageDataLoaded = 0; // the listing whose details were loaded, 0 for none

// One protected block. Its own output buffer (thrown away at the end) keeps
// anything printed inside it off the page; its own error handler logs PHP's
// warnings and notices instead of printing them. A warning doesn't stop the
// values loading; a thrown error blanks them. Both are undone in "finally", so
// the page's own handler and buffers are as they were.
$_lusterPageDataLevel = ob_get_level();
ob_start();
set_error_handler(static function (int $errno, string $errstr, string $errfile = '', int $errline = 0): bool {
    if ((error_reporting() & $errno) !== 0) {
        error_log('Luster page-data.php: ' . $errstr . ' in ' . $errfile . ' on line ' . $errline);
    }
    return true;
});

try {
    $_lusterRoot = dirname(__DIR__, 2);

    if (is_file($_lusterRoot . '/vendor/autoload.php') && is_file($_lusterRoot . '/config/app.php')) {
        defined('LUSTER_BASE') || define('LUSTER_BASE', $_lusterRoot);

        /** @var \Luster\Core\Application $_lusterApp */
        $_lusterApp = require $_lusterRoot . '/bootstrap.php';

        // The site's details come from the config alone: no database connection.
        $_lusterSiteValues = PageData::siteValues($_lusterApp->getConfig());
        $luster_site_name  = $_lusterSiteValues['luster_site_name'];
        $luster_site_url   = $_lusterSiteValues['luster_site_url'];
        $luster_owner_name = $_lusterSiteValues['luster_owner_name'];

        if ($_lusterPageDataId > 0) {
            // Any status: upcoming, inactive, closed and adopted-out listings too.
            $_lusterPageDataRead = PageData::readListing($_lusterApp, $_lusterPageDataId);

            if ($_lusterPageDataRead !== null) {
                $_lusterListingValues = PageData::listingValues(
                    $_lusterPageDataRead['listing'],
                    $_lusterPageDataRead['description'],
                    $_lusterPageDataRead['image'],
                    $_lusterPageDataRead['lifecycle'],
                    (string) ($luster_date_format ?? ''),
                    $_lusterPageDataRead['type'],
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
                $_lusterPageDataLoaded           = $_lusterPageDataId;
            }
        }
    } else {
        error_log('Luster page-data.php: Luster is not installed correctly (no vendor/autoload.php or config/app.php in ' . $_lusterRoot . ')');
    }
} catch (\Throwable $_lusterPageDataError) {
    error_log('Luster page-data.php: ' . get_class($_lusterPageDataError) . ': ' . $_lusterPageDataError->getMessage());

    // The listing's details are all or nothing. The site's stay when they loaded
    // before the error (the config was fine; a listing read failed).
    $luster_listing_title            = '';
    $luster_page_title               = '';
    $luster_listing_subject          = '';
    $luster_listing_subject_or_title = '';
    $luster_listing_url              = '';
    $luster_listing_description      = '';
    $luster_description              = '';
    $luster_meta_description         = '';
    $luster_stat_opened              = '';
    $luster_listing_image_url        = '';
    $luster_listing_status           = '';
    $_lusterPageDataLoaded           = 0;
} finally {
    restore_error_handler();
    while (ob_get_level() > $_lusterPageDataLevel) {
        ob_end_clean();
    }
}

// The stats box's numbers belong to the listing they were counted for
// ($_lusterStatsListingId, set by stats.php). When this page has moved to another
// listing, or to none, they're blanked, so they never sit beside another listing's
// title. A stats box drawn earlier for this same listing keeps them.
if ($_lusterPageDataLoaded === 0 || ($_lusterStatsListingId ?? 0) !== $_lusterPageDataLoaded) {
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
}
