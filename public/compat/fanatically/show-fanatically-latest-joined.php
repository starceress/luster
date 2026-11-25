<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-latest-joined.php. Drop
 this file and luster-bridge.php into your Fanatically folder to replace the
 original "latest joined listing" spotlight. No listing ID is needed. The
 output is rendered by Luster's latest-joined-listing embed.

 It picks the way Fanatically's own file did: the joined listing with the
 highest Fanatically ID that's still approved and showing, among the joined
 listings imported from this Fanatically site (LUSTER_FN_SOURCE in
 luster-bridge.php, which you only need when you imported more than one
 Fanatically site). Joined listings you add in Luster don't show here; for
 those, use Luster's own Latest Joined Listing embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'latest-joined', get_defined_vars());
}
