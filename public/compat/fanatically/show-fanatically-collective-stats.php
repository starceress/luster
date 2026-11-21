<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-collective-stats.php.
 Drop this file and luster-bridge.php into your Fanatically folder to replace
 the original collective-wide statistics display. No listing ID is needed.
 The output is rendered by Luster's collective-stats embed. Afterwards the
 page has every count the embed sets ($luster_owned, $owned, $joined and the
 rest), the same as including the embed directly.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    $luster_bridge_result = \Luster\Support\CompatBridge::run('fanatically', 'collective-stats', get_defined_vars());
    extract($luster_bridge_result['exports']);
    echo $luster_bridge_result['html'];
    unset($luster_bridge_result);
}
