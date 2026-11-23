<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-kim-stats.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original. It
 prints one short line with how many approved KIM sign-ups there are, like
 <p class="fl-kim-stats">12 approved sign-ups</p>. Listing Admin's pending
 count and last-updated date aren't shown. No listing is needed. While the KIM
 add-on is switched off, it prints nothing.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'kim-stats', get_defined_vars());
}
