<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for show_codes.php, which Enthusiast itself never had:
 Fanatically added it to Enthusiast folders. Drop this file and
 luster-bridge.php into your Enthusiast folder to replace it. The listing is
 auto-detected from Enthusiast's $listing variable, and the page shows that
 listing's codes with the donation form under them, as Fanatically's did.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('enthusiast', 'codes', get_defined_vars());
}
