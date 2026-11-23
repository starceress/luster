<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Stands in for Enthusiast's show_credits.php, which printed Enthusiast's
 "Powered by" line. Luster adds its own "Powered by Luster" line after the
 first embed on the page, so this only leaves a note in the page source. A
 page that still includes it keeps working; take the include out whenever you
 like.
*/

echo '<!-- Luster compat: show_credits.php printed Enthusiast\'s credit line. Luster\'s embeds have their own, so this shows nothing. -->';
