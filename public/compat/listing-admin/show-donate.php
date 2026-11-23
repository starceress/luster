<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for show-donate.php, a file Fanatically added to Listing
 Admin folders (Listing Admin's own donation page uses show-codes-form.php). It
 shows the codes, then the form to donate one, as Fanatically's did. The
 listing is auto-detected from Listing Admin's $fKey variable; $fKey = 0 (or no
 number at all) shows the collective's codes. A number with no link in Luster
 shows an error, never the collective's.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'donate', get_defined_vars());
}
