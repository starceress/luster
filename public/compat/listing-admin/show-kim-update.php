<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-kim-update.php. Drop this file
 and luster-bridge.php into your Listing Admin folder to replace the original
 KIM (Keep In Mind) member update form. Like Listing Admin's own KIM page, it's
 for the whole collective, so it needs no listing and doesn't read $fKey. The
 form is drawn by Luster's kim-update embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'kim-update', get_defined_vars());
}
