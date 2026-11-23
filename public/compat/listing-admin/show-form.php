<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-form.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original
 affiliates list and contact/affiliation form. The listing is auto-detected
 from Listing Admin's $fKey variable; $fKey = 0 (or no number at all) is the
 collective. A number with no link in Luster shows an error, never the
 collective's.

 Listing Admin had one form with a reason menu. Luster has two, so this shows
 the affiliates list, then Luster's contact form, then its affiliate
 application form. It reads Listing Admin's settings:
   $fWhich = 'list', 'form' or 'both' (the default) picks the list, the
   forms, or both;
   $fClose = 'y' shows one line saying the forms are closed, instead of them;
   $turnCon = 0 leaves the contact form out, $turnAff = 0 the application form.
 Luster's own settings still count: the application form only shows while
 the listing (or, for 0, the collective) takes affiliate applications, and
 the contact form only while it's switched on. $antispam and $captcha make no
 difference, because Luster's spam protection always runs.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'form', get_defined_vars());
}
