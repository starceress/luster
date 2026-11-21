<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-codes.php. Drop this
 file and luster-bridge.php into your Fanatically folder to replace the
 original fan codes display + donation form. The listing is auto-detected
 from Fanatically's $fanatically_listing_id variable (0 or no number = collective
 codes) and rendered by Luster's codes embed. A number with no link in Luster
 shows an error, never the collective's codes. $luster_append_submit tells the
 codes embed to safely append the donation form after the gallery itself —
 the purpose-built, safe equivalent of Fanatically's combined display, with
 no risk of double-rendering the form or double-consuming its flash state.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'codes', get_defined_vars());
}
