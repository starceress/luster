<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-codes-form.php. Drop this file
 and luster-bridge.php into your Listing Admin folder to replace the original
 fan code submission form. The listing is auto-detected from Listing Admin's
 $fKey variable and the form is rendered by Luster's codes-submit embed.
 $fKey = 0 (or no number at all) shows the collective's form; a number with
 no link in Luster shows an error, never the collective's.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'codes-form', get_defined_vars());
}
