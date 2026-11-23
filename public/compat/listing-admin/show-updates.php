<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-updates.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original
 updates feed. The listing is auto-detected from Listing Admin's $fKey
 variable and its news is drawn by Luster's news feed embed. $fKey = 0 (or no
 number at all) shows Luster's collective news feed: only the posts made for the
 whole collective. Listing Admin's collective page mixed every listing's news
 in too ($show_all = 'y'); Luster has no feed that does. A number with no link
 in Luster shows an error, never the collective's.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'updates', get_defined_vars());
}
