<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-codes.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original
 fan codes gallery. The listing is auto-detected from Listing Admin's $fKey
 variable and the codes are rendered by Luster's codes embed. $fKey = 0 (or
 no number at all) shows the collective's codes; a number with no link in
 Luster shows an error, never the collective's.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'codes', get_defined_vars());
}
