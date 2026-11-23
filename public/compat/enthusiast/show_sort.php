<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Enthusiast's show_sort.php. Drop this file and
 luster-bridge.php into your Enthusiast folder to replace the original member
 sort controls. Luster's member list has its sort links built in, so this
 draws the whole list. Enthusiast's members snippet includes show_members.php
 right after this file: that one then shows nothing, so the page still has
 one list. Luster settings like $luster_per_page go above this file.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('enthusiast', 'sort', get_defined_vars());
}
