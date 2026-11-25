<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-kim-members.php. Drop this file
 and luster-bridge.php into your Listing Admin folder to replace the original
 KIM (Keep In Mind) member list. Like Listing Admin's own KIM page, it needs no
 listing and doesn't read $fKey: it shows Luster's KIM overview, or one
 listing's sign-ups when the address has ?sort=<Listing Admin listing number>
 (Listing Admin's own links) or ?kim_id=<Luster listing ID> (the links the KIM
 list makes on this page, which keep the page's own address parameters). The
 page's own ?id= never picks a listing. A listing picked by hand with
 $luster_listing_id always wins.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'kim-members', get_defined_vars());
}
