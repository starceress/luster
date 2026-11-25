<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-kim.php. Drop this file
 and luster-bridge.php into your Fanatically folder to replace the original
 combined KIM (Keep In Mind) member list + sign-up form. Like Fanatically's,
 it shows the list, then the sign-up form:

  - with a listing ($fanatically_listing_id, or $listing_id when the page
    doesn't set that one): that listing's approved sign-ups, and the form with
    that listing picked;
  - without one: every listing's approved sign-ups under its name, at most 50
    a listing with a "See all" link past that, 25 listings a page.

 The list's own links ("See all", the page numbers) use ?kim_id= and keep the
 page's own address parameters. The page's own ?id= never picks a listing.
 Fanatically's "Add yourself" button opened the form with JavaScript, so the
 form simply shows.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'kim', get_defined_vars());
}
