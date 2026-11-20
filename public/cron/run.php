<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The checking link, for a free scheduling site (like cron-job.org) to open once a
 day, so the owner's own emails (the overdue reminder, the pending digest, the
 update notice) get checked on time even on a quiet site.

   https://example.com/luster/public/cron/run.php?token=<the token>

 The link, with its token, is in Settings > Notifications, which can also make a
 new token. Without the right token it answers 403 and runs nothing. With it, it
 runs whatever is due and answers with a little JSON. No session.
 See Luster\Support\CheckingLink.
*/

declare(strict_types=1);

set_time_limit(300);

defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

/** @var \Luster\Core\Application $app */
$app = require LUSTER_BASE . '/bootstrap.php';

\Luster\Support\CheckingLink::handle($app);
