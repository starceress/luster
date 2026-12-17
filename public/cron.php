<?php

declare(strict_types=1);

/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 CLI cron entry point for scheduled admin notifications.

 Runs the same checks that run on admin page loads (Support\ScheduledChecks),
 independently of any admin session, so they run even when no admin has
 signed in recently.

 Usage:
   php /path/to/luster/public/cron.php

 Suggested cron schedule (cPanel / plain crontab):
   0 8 * * * php /path/to/luster/public/cron.php >> /path/to/luster/storage/logs/cron.log 2>&1

 Each run sends whichever of these are due. Each is claimed before it's sent, so
 a run that overlaps an admin page never sends the same email twice:
   1. Overdue listings: emails when a listing hasn't been updated in N days.
      Checked at most once a day (overdue_notify_last_sent).
   2. Pending items digest: a summary of pending members, affiliate requests,
      code submissions, etc. At most once a week (pending_digest_last_sent), and
      only when something's waiting; an empty queue is looked at again every
      6 hours (pending_digest_last_checked).
   3. Luster updates: asks GitHub once a day (update_live_fetch_last_attempt),
      and emails once per new version (update_notified_version). An email that
      didn't go is tried again a day later (update_notify_claim).

 All three respect their admin-panel on/off switches (overdue_notify_enabled,
 pending_digest_enabled, update_email_notify), and need a Contact Email
 (owner_email) to send anything.

 It also removes what finished imports kept for their 2 hours (an old site's
 uploaded tables and files, Import\ImportKeeps) once that time is up, as
 signed-in admin pages do.

 This script must be run via PHP CLI. Web requests are refused with a 403.
*/

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

/** @var \Luster\Core\Application $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

$app->runScheduledNotifications(\Luster\Support\ScheduledChecks::TASK);
$app->removeExpiredImportKeeps();
$app->removeExpiredCountryLists();
