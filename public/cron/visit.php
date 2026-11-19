<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Where a visitor's browser starts the owner's own emails (the overdue reminder,
 the pending digest, the update notice). When one is due, Luster's lists and
 forms add public/assets/js/luster-checks.js to the page, and once the page has
 loaded, that script asks for this URL as an image.

 It answers with a 1x1 image straight away, then runs whatever is due: no job
 starts after 10 seconds, and at most one email is tried. When nothing is due
 it only reads the next-due time, so opening it directly does nothing.

 No token and no session. Settings > Notifications can switch visitors off.
 See Luster\Support\VisitorChecks.
*/

declare(strict_types=1);

defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

/** @var \Luster\Core\Application $app */
$app = require LUSTER_BASE . '/bootstrap.php';

\Luster\Support\VisitorChecks::handleVisit($app);
