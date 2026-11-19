/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Starts the site owner's reminder emails from a visitor's browser. Luster's
 lists and forms only add this script when one of those emails is due:

   <script src=".../assets/js/luster-checks.js" data-url=".../cron/visit.php" async></script>

 It waits until the page has finished loading, so it never slows the page
 down, then asks for data-url as an image. Luster does the rest on its own.
*/
(function () {
    'use strict';

    // Read this straight away: document.currentScript is only set while the
    // script first runs, and is null by the time the page's load event fires.
    var script = document.currentScript;
    var url = script ? script.getAttribute('data-url') : null;
    if (!url) {
        return;
    }

    function startChecks() {
        // A new number each time, so nothing between here and Luster hands back
        // an answer it kept from before.
        var image = new Image();
        image.src = url + (url.indexOf('?') === -1 ? '?' : '&') + 't=' + new Date().getTime();
    }

    if (document.readyState === 'complete') {
        // Added after the page had already loaded.
        startChecks();
    } else {
        window.addEventListener('load', startChecks);
    }
}());
