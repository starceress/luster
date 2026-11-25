<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-head.php. Include it
 inside your page's <head>, where the old one went. It finds the listing the
 way the other files do ($fanatically_listing_id, or $listing_id when the page
 doesn't set that one), then does what Fanatically's did:

  - sets $fan_title, $fan_subject, $fan_description, $fan_url, $fan_image_url
    (the picture's address the way Luster's embeds use it) and $fan_listing
    (id, title, subject, url, description, status, opened_date, image_url) for
    your own <head> code. Like Fanatically's, these aren't escaped, so escape
    them when you print them;
  - prints the <title> and meta tags Fanatically's default head.php printed.
    Set $luster_head_tags = false; before the include to print only your own.

 Nothing it prints shows on the page. When it can't show the listing, every
 $fan_* is empty and the reason is in an HTML comment.
*/

$fan_title       = '';
$fan_subject     = '';
$fan_description = '';
$fan_url         = '';
$fan_image_url   = '';
$fan_listing     = [];

$luster_bridge_quiet = true;
require __DIR__ . '/luster-bridge.php';
unset($luster_bridge_quiet);

if ($luster_bridge_ready) {
    $luster_bridge_result = \Luster\Support\CompatBridge::run('fanatically', 'head', get_defined_vars());
    extract($luster_bridge_result['exports']);
    echo $luster_bridge_result['html'];
    unset($luster_bridge_result);
}
