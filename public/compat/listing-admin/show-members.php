<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-members.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original
 member list. The listing is auto-detected from Listing Admin's $fKey
 variable and the member list is rendered by Luster's members embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'members', get_defined_vars());
}
