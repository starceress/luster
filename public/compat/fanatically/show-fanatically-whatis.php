<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-whatis.php. It prints
 the answer to "What is a Fanlisting?" in The Fanlistings Network's own words,
 from its FAQ at thefanlistings.org. Fanatically's file used wording of its
 own and needed a listing. This text doesn't use the listing, so it works on
 any page, and it doesn't load Luster at all.
*/

echo '<div class="fl-whatis"><p>A fanlisting is simply an online list of fans of a subject, such as a TV show, '
    . 'actor, or musician, that is created by an individual and open for fans from around the world to join. '
    . 'There are no costs, and the only requirements to join a fanlisting are your name and country. '
    . 'Fanlistings do not have to be large sites (although some are), they are just a place where you can sign '
    . 'up with other fans.</p></div>';
