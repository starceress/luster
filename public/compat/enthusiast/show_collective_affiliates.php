<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Enthusiast's collective affiliates display. Drop this
 file and luster-bridge.php into your Enthusiast folder to replace the original
 collective affiliates page. No listing ID is needed because this shows
 site-wide affiliates. The output is rendered by Luster's affiliates embed
 for the collective.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('enthusiast', 'collective_affiliates', get_defined_vars());
}
