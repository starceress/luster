<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-delete.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original
 "remove me" form. The listing is auto-detected from Listing Admin's $fKey
 variable. Luster's update form does the removing: a member signs in, then
 chooses to leave.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'delete', get_defined_vars());
}
