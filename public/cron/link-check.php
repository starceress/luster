<?php

declare(strict_types=1);

/**
 * Auto link-check cron endpoint.
 *
 * Call this URL from your hosting cron manager, once an hour if you can (once a
 * day works too, a long list just takes longer). A new run starts when 30 days
 * have passed since the last one finished (or straight away with ?force=1). Each
 * call checks affiliates and joined listings for about two minutes, saves where
 * it got to, and the next call carries on, so one call never has to do the whole
 * list. Affiliates get the same deep backlink search as the Link Checker page.
 * The work itself is Luster\Support\AutoLinkCheck.
 *
 * Authentication: secret token passed as ?token=<value>
 * The token is stored in lstr_site_settings under key 'auto_link_check_token'.
 * Generate or rotate it via Admin → Link Checker → Auto Link Check.
 */

set_time_limit(300);
header('Content-Type: application/json');

defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

/** @var \Luster\Core\Application $app */
$app = require LUSTER_BASE . '/bootstrap.php';

$db       = $app->getDatabase();
$settings = new \Luster\Repositories\SiteSettingsRepo($db);

// --- Token auth

$expected  = (string) ($settings->get('auto_link_check_token', '') ?? '');
$submitted = (string) ($_GET['token'] ?? '');

if ($expected === '' || !hash_equals($expected, $submitted)) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit();
}

// --- Run this call's slice

$force = isset($_GET['force']) && $_GET['force'] === '1';

// AutoLinkCheck::for() looks for the same addresses the Link Checker page does: the
// saved Reciprocal URL (or else the Website Public URL), and for a listing's
// affiliate that listing's own address too (ReciprocalUrl).
try {
    $result = \Luster\Support\AutoLinkCheck::for($app)->run($force);
} catch (\Throwable $e) {
    // Only reading the settings or taking the run can fail this far out; the
    // checks themselves report their errors in the reply.
    http_response_code(500);
    $result = ['ok' => false, 'error' => 'The link check could not start: ' . $e->getMessage()];
}

echo json_encode($result);
exit();
