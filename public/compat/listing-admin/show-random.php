<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-random.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original. It
 reads the same settings, with the same defaults:
   $show_owned = 'y' shows one of your listings (off unless the page says so);
   $show_joined = 'n' hides the joined listing (on unless the page says so);
   $show_owned_rotate / $show_joined_rotate = 'y' picks a random one instead of
   the newest.
 Luster shows one of each, so $show_owned_number and $show_joined_number make
 no difference. No listing is needed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'random', get_defined_vars());
}
