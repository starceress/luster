<?php

declare(strict_types=1);

/*
 Runs the real controllers behind public sign-ins, member removal, renames, resets
 and KIM Update against a fresh in-memory SQLite database for each scenario in a JSON
 file, one step after another, and prints what happened as JSON. Its tests run this
 in a child PHP process so mail() can be pointed at capture-mail.php through
 -d sendmail_path, which can't be changed at runtime, and error_log() at a file
 through -d error_log.

 Usage: php -d sendmail_path="<php> capture-mail.php <mail file>" -d error_log=<log file>
            member-auth-harness.php <scenarios.json> <mail file> <log file>

 A scenario: {"layout": "owned"|"enth", "no_migration": bool, "queue_updates": bool,
   "php_zone": "Europe/Berlin", "db_now": "2031-06-15 12:00:00",
   "owner_notices": bool, "owner_email": "...", "listing_emails": {"1": "..."},
   "members": [{"listing": 1, "email": "...", "name": "...", "password": "...", "md5": bool, "status": "..."}],
   "steps": [{"do": "...", ...}]}

 php_zone and db_now set PHP's zone and freeze what the database's NOW() says, to put
 the two clocks far apart. Without them, NOW() follows PHP's clock.

 Listings: 1 Moon and 2 Sun. A step can drop a member table ("drop_member_table") or
 blank a listing's table name ("blank_member_table"); a dropped table reads back as null.
 Steps are in the switch below. GET_LOCK and friends are
 TracingPdo's scripted versions, so a test can make a chosen lock refuse and see the
 order of every lock, read and write. Waiting for a lock really happening is checked
 on MariaDB instead, because this is only ever one connection.
*/

use Luster\Addons\Adoption\Controllers\AdoptionAdminController;
use Luster\Addons\Adoption\Controllers\AdoptPublicController;
use Luster\Addons\Kim\Controllers\KimAdminController;
use Luster\Addons\Kim\Controllers\KimResetController;
use Luster\Addons\Kim\Controllers\KimSignupController;
use Luster\Addons\Kim\Controllers\KimUpdateController;
use Luster\Addons\Kim\KimMemberRepo;
use Luster\Addons\Kim\KimPasswordResetRepo;
use Luster\Addons\Kim\KimSignIn;
use Luster\Addons\Rules\Controllers\RulesPublicController;
use Luster\Addons\Rules\RulesGate;
use Luster\Controllers\Admin\AffiliateController;
use Luster\Controllers\Admin\AuthController;
use Luster\Controllers\Admin\GlobalCodesController;
use Luster\Controllers\Admin\ListingController;
use Luster\Controllers\Admin\MemberController;
use Luster\Controllers\Admin\BulkEmailController;
use Luster\Controllers\Admin\EmailsController;
use Luster\Controllers\Admin\EmailTemplatesController;
use Luster\Controllers\Admin\PendingUpdateController;
use Luster\Controllers\Public\AffiliateApplyController;
use Luster\Controllers\Public\CodesSubmitController;
use Luster\Controllers\Public\CollectiveUpdateController;
use Luster\Controllers\Public\ContactController;
use Luster\Controllers\Public\JoinController;
use Luster\Controllers\Public\ResetController;
use Luster\Controllers\Public\UpdateController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\MemberFormSessionService;
use Luster\Core\Request;
use Luster\Middleware\AuthMiddleware;
use Luster\Repositories\CollectiveUpdateTokenRepo;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\FanPasswordResetRepo;
use Luster\Repositories\MemberFormSessionRepo;
use Luster\Support\BulkEmailAudience;
use Luster\Support\FormGuard;
use Luster\Support\MemberRemoval;
use Luster\Support\MemberSignIn;
use Luster\Support\QueuedUpdateApplier;
use Luster\Support\VisitorChecks;
use Luster\Tests\Unit\Support\ReadyForm;
use Luster\Tests\Unit\Support\TracingPdo;

$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';

require __DIR__ . '/upload-function-stand-ins.php';

[, $scenarioFile, $mailFile, $logFile] = $argv + [null, '', '', ''];
if (!is_file((string) $scenarioFile) || $mailFile === '' || $logFile === '') {
    fwrite(STDERR, "usage: member-auth-harness.php <scenarios.json> <mail file> <log file>\n");
    exit(2);
}

// Never risk real mail: refuse to run unless mail() goes to the capture script.
if (!str_contains((string) ini_get('sendmail_path'), 'capture-mail.php')) {
    fwrite(STDERR, "member-auth-harness.php: sendmail_path must point at capture-mail.php\n");
    exit(3);
}

if (!defined('LUSTER_BASE')) {
    define('LUSTER_BASE', $root);
}

/** A cheap hash, because the default cost takes about a second. Sign-in upgrades it. */
function cheapHash(string $password): string
{
    return password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
}

/** @return array{0: Application, 1: TracingPdo} */
function authFixture(string $root, array $s): array
{
    $isOwned = $s['layout'] === 'owned';

    $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_member_auth_harness_' . uniqid('', true) . '.php';
    file_put_contents($cfgPath, '<?php return ' . var_export([
        'enth_table_prefix' => $isOwned ? '' : 'enth_',
        'db_name'           => 'lstr_test',
        'app_url'           => $s['app_url'] ?? 'https://luster.test',
        'site_url'          => $s['site_url'] ?? 'https://fans.test',
        'site_name'         => 'Test Collective',
        'owner_name'        => 'Owner',
        'owner_email'       => $s['owner_email'] ?? 'owner@example.com',
    ] + (!empty($s['smtp_fail']) ? ['smtp_enabled' => '1', 'smtp_host' => '127.0.0.1', 'smtp_port' => 1] : []), true) . ';');
    $app = new Application($root, $cfgPath);
    unlink($cfgPath);

    $pdo = TracingPdo::memory();
    $pdo->sqliteCreateFunction('NOW', static fn(): string => $s['db_now'] ?? date('Y-m-d H:i:s'));
    $pdo->sqliteCreateFunction('CURDATE', static fn(): string => date('Y-m-d'));
    // MySQL's RAND(), for the collective stats' random listing.
    $pdo->sqliteCreateFunction('RAND', static fn(): float => mt_rand() / mt_getrandmax(), 0);
    $prop = new ReflectionProperty(Database::class, 'pdo');
    $prop->setAccessible(true);
    $prop->setValue($app->getDatabase(), $pdo);

    if ($isOwned) {
        $pdo->exec("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, opened TEXT NULL)");
    } else {
        $pdo->exec("CREATE TABLE enth_fanlistings (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '',
            additional_info TEXT NOT NULL DEFAULT '', category INTEGER NOT NULL DEFAULT 0,
            upcoming INTEGER NOT NULL DEFAULT 0, trouble INTEGER NOT NULL DEFAULT 0, opened TEXT NULL)");
    }

    // case_insensitive makes addresses compare the way they do in MySQL, ignoring capitals.
    $emailCollation = !empty($s['case_insensitive']) ? ' COLLATE NOCASE' : '';
    foreach ([1 => ['Moon FL', 'fl_moon'], 2 => ['Sun FL', 'fl_sun']] as $id => [$title, $table]) {
        // column_types narrows one listing's columns: {"2": {"email": "VARCHAR(64)"}}.
        $narrow    = $s['column_types'][$id] ?? [];
        $emailType = (string) ($narrow['email'] ?? $s['email_column_type'] ?? 'TEXT') . $emailCollation;
        $cName     = (string) ($narrow['name'] ?? 'TEXT');
        $cPassword = (string) ($narrow['password'] ?? 'TEXT');
        if ($isOwned) {
            $pdo->prepare('INSERT INTO owned (listingid, title, url, email, subject, dbtable) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$id, $title, 'https://fans.test/' . $table . '/', $s['listing_emails'][$id] ?? '', 'The ' . $title, $table]);
            $pdo->exec("CREATE TABLE {$table} (
                email {$emailType} NOT NULL PRIMARY KEY, name {$cName} NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, password {$cPassword} NOT NULL DEFAULT '',
                showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1, added TEXT NULL)");
        } else {
            $pdo->prepare('INSERT INTO enth_fanlistings (id, name, url, email, subject, dbprefix) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$id, $title, 'https://fans.test/' . $table . '/', $s['listing_emails'][$id] ?? '', 'The ' . $title, $table . '_']);
            $pdo->exec("CREATE TABLE {$table}_members (
                id INTEGER PRIMARY KEY AUTOINCREMENT, email {$emailType} NOT NULL DEFAULT '', name {$cName} NOT NULL DEFAULT '',
                country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', approved INTEGER NOT NULL DEFAULT 1,
                password {$cPassword} NOT NULL DEFAULT '', showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1,
                added TEXT NULL, updated TEXT NULL)");
        }
    }

    $stampColumn = !empty($s['no_migration']) ? '' : ', member_stamp TEXT NULL';
    $pdo->exec("CREATE TABLE lstr_member_form_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL, fanlisting_id INTEGER NOT NULL, member_email TEXT NOT NULL,
        allowed_action TEXT NOT NULL, expires_at TEXT NOT NULL, used_at TEXT NULL, created_at TEXT NULL{$stampColumn})");
    $pdo->exec("CREATE TABLE lstr_listing_lifecycle (
        fanlisting_id INTEGER PRIMARY KEY, lifecycle_status TEXT NOT NULL, archived_at TEXT NULL,
        legacy_upcoming INTEGER NOT NULL DEFAULT 0, legacy_trouble INTEGER NOT NULL DEFAULT 0,
        adopted_to_name TEXT NULL, adopted_to_url TEXT NULL, archive_note TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_fanlisting_settings (
        fanlisting_id INTEGER PRIMARY KEY, last_updated TEXT NULL, listing_type TEXT NULL,
        form_url_join TEXT NOT NULL DEFAULT '', form_url_update TEXT NOT NULL DEFAULT '', form_url_reset TEXT NOT NULL DEFAULT '',
        form_url_codes_submit TEXT NOT NULL DEFAULT '', codes_submit_enabled INTEGER NOT NULL DEFAULT 1,
        db_host TEXT NOT NULL DEFAULT '', db_name TEXT NOT NULL DEFAULT '', db_user TEXT NOT NULL DEFAULT '',
        db_pass TEXT NOT NULL DEFAULT '', country_field_enabled INTEGER NULL, queue_updates INTEGER NOT NULL DEFAULT 0,
        success_template TEXT NULL, contact_enabled INTEGER NOT NULL DEFAULT 1, contact_recipient TEXT NULL,
        form_url_contact TEXT NOT NULL DEFAULT '', affiliate_apply_enabled INTEGER NOT NULL DEFAULT 1,
        form_url_affiliate_apply TEXT NOT NULL DEFAULT '', redirect_url_affiliate_apply TEXT NOT NULL DEFAULT '',
        affiliate_apply_sent_template TEXT NULL, for_adoption INTEGER NOT NULL DEFAULT 1,
        description TEXT NULL, stat_newmembers_limit INTEGER NULL, members_per_page INTEGER NULL,
        stats_template TEXT NULL, members_template TEXT NULL, pagination_template TEXT NULL)");
    foreach ([1, 2] as $id) {
        $pdo->prepare("INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated, listing_type, queue_updates) VALUES (?, '2020-01-01', 'fanlisting', ?)")
            ->execute([$id, !empty($s['queue_updates']) ? 1 : 0]);
    }
    $pdo->exec("CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_rate_limits (
        id INTEGER PRIMARY KEY AUTOINCREMENT, identifier TEXT NOT NULL, action TEXT NOT NULL,
        attempts INTEGER NOT NULL DEFAULT 1, last_attempt TEXT NULL, blocked_until TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_blacklist (id INTEGER PRIMARY KEY AUTOINCREMENT, pattern TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', created_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_email_templates (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, type TEXT NOT NULL,
        enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '')");
    // Most scenarios are about something else, so the owner's notices stay out of their
    // mail unless a scenario asks for them. These are the same rows the Emails page saves
    // when a notice is switched off.
    if (empty($s['owner_notices'])) {
        foreach (['notify_join', 'notify_update', 'notify_code', 'notify_kim_update', 'notify_coll_update'] as $type) {
            foreach ([0, -1] as $scope) {
                $pdo->prepare('INSERT INTO lstr_email_templates (fanlisting_id, type, enabled) VALUES (?, ?, 0)')->execute([$scope, $type]);
            }
        }
    }
    $pdo->exec("CREATE TABLE lstr_error_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL DEFAULT 'error', message TEXT NOT NULL,
        source TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE lstr_codes (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, filename TEXT NOT NULL DEFAULT '',
        name TEXT NULL, width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0, size_id INTEGER NULL,
        donor_id INTEGER NULL, category_id INTEGER NULL, status TEXT NOT NULL DEFAULT 'approved', submitter_name TEXT NULL,
        submitter_email TEXT NULL, submitter_url TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE lstr_affiliates (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, name TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '', email TEXT NULL, image TEXT NULL, status TEXT NOT NULL DEFAULT 'approved',
        active INTEGER NOT NULL DEFAULT 1, application_message TEXT NULL, pending INTEGER NOT NULL DEFAULT 0,
        added_at TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0)");
    $pdo->exec("CREATE TABLE lstr_adoption_applications (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '',
        email TEXT NOT NULL DEFAULT '', url TEXT NULL, message TEXT NULL, status TEXT NOT NULL DEFAULT 'pending',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE lstr_activity_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
        description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_member_link_checks (
        id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL, member_email TEXT NOT NULL,
        member_name TEXT NOT NULL DEFAULT '', member_url TEXT NOT NULL DEFAULT '', link_status TEXT NOT NULL DEFAULT 'unchecked',
        link_redirect_url TEXT NULL, link_checked_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_fan_password_resets (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, email TEXT NOT NULL,
        token_hash TEXT NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NULL)");
    $reviewStateColumn = !empty($s['no_review_state']) ? '' : ', review_state TEXT NULL';
    $pdo->exec("CREATE TABLE lstr_pending_updates (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, member_email TEXT NOT NULL{$emailCollation},
        changes TEXT NOT NULL DEFAULT '', submitted_at TEXT NOT NULL DEFAULT '2026-01-01 00:00:00'{$reviewStateColumn})");
    $pdo->exec("CREATE TABLE lstr_collective_update_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL, email TEXT NOT NULL,
        expires_at TEXT NOT NULL, used_at TEXT NULL, created_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_kim_members (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '', password TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 1,
        granted INTEGER NOT NULL DEFAULT 0, added_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE lstr_kim_password_resets (
        id INTEGER PRIMARY KEY AUTOINCREMENT, kim_member_id INTEGER NOT NULL, token_hash TEXT NOT NULL,
        expires_at TEXT NOT NULL, created_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_admin_users (
        id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL, email TEXT NOT NULL DEFAULT '',
        display_name TEXT NULL, password TEXT NOT NULL DEFAULT '', last_login TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_admin_remember_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NOT NULL, token_hash TEXT NOT NULL, expires_at TEXT NOT NULL,
        device_label TEXT NULL, last_used_at TEXT NULL, user_agent_hint TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE lstr_password_resets (
        id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NOT NULL, token_hash TEXT NOT NULL,
        expires_at TEXT NOT NULL, used INTEGER NOT NULL DEFAULT 0, created_at TEXT NULL)");

    // Every add-on switched on, under its real key, the way a fresh install has them.
    // The "addon_off" step switches one off, the way Disable on the Add-ons page does.
    $pdo->exec("CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, installed_at TEXT NULL)");
    foreach (array_keys($app->discoverAddons()) as $key) {
        $pdo->prepare('INSERT INTO lstr_addons (addon_key) VALUES (?)')->execute([$key]);
    }

    // An install whose emails were just checked: nothing is due till 2100, so no embed
    // carries the check's script tag (VisitorChecks). A scenario makes it due with an
    // "sql" step, or deletes the row, like an install updated from before these checks.
    $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')
        ->execute(['scheduled_checks_next_due', '4102444800 1']);

    $pdo->statements = [];

    return [$app, $pdo];
}

/**
 * Application reads which add-ons are on once a request and keeps it. Each step
 * stands for its own request, so it reads them again.
 */
function forgetAddons(Application $app): void
{
    static $loaded = null;
    $loaded ??= new ReflectionProperty(Application::class, 'addonsLoaded');
    $loaded->setValue($app, false);
}

/**
 * VisitorChecks gives the script tag to the first embed on a page only, and remembers
 * that for the request. Each step is a new page, unless it says "same_page".
 */
function forgetVisitorTag(): void
{
    static $decided = null;
    $decided ??= new ReflectionProperty(VisitorChecks::class, 'tagDecided');
    $decided->setValue(null, false);
}

/**
 * RulesGate remembers which listings' rules gates a page already has, for the request,
 * so the join form and rules-gate.php draw one between them. Each step is a new page,
 * unless it says "same_page".
 */
function forgetRulesGates(): void
{
    static $onPage = null;
    $onPage ??= new ReflectionProperty(RulesGate::class, 'onPage');
    $onPage->setValue(null, []);
}

function memberTable(string $layout, int $listing): string
{
    return ($listing === 2 ? 'fl_sun' : 'fl_moon') . ($layout === 'owned' ? '' : '_members');
}

function dbprefixOf(string $layout, int $listing): string
{
    return ($listing === 2 ? 'fl_sun' : 'fl_moon') . ($layout === 'owned' ? '' : '_');
}

function insertMember(TracingPdo $pdo, string $layout, array $m): void
{
    $listing = (int) ($m['listing'] ?? 1);
    $status  = $m['status'] ?? 'approved';
    $row     = [
        'email'    => $m['email'],
        'name'     => $m['name'] ?? 'A Fan',
        'country'  => $m['country'] ?? 'Canada',
        'url'      => $m['url'] ?? '',
        'password' => !empty($m['md5']) ? md5($m['password']) : cheapHash($m['password'] ?? 'a-password-1'),
        'added'    => $m['added'] ?? date('Y-m-d'),
        'showurl'  => $m['showurl'] ?? 1,
    ] + ($layout === 'owned'
        ? ['pending' => ['approved' => 0, 'pending' => 1, 'rejected' => 2][$status]]
        : ['approved' => $status === 'approved' ? 1 : 0]);
    $sql = 'INSERT INTO ' . memberTable($layout, $listing) . ' (' . implode(', ', array_keys($row)) . ') VALUES ('
        . implode(', ', array_map([$pdo, 'quote'], array_values($row))) . ')';
    $pdo->quiet($sql);
}

/**
 * Runs a real public/embed file for a listing on this fixture's database. An embed boots
 * from the live config/app.php beside it, so it runs from a copy in a temp folder whose
 * bootstrap.php hands back this fixture's Application. The session is already running.
 *
 * @param array<string, string> $vars The host page's $luster_* values going in.
 * @param string|null $url The address the browser is on, when its query string matters.
 * @param bool $echo Let it print, as a page without $luster_return does, instead of giving it back.
 * @param array<string, string>|null $post A form sent to it (a POST) instead of just opening it.
 * @return array{html: string, printed: string, vars: array<string, mixed>} What it gave back,
 *         what it printed (which should be nothing without $echo), and those values after.
 */
function drawEmbed(Application $app, string $root, string $embed, int $listing, array $vars, ?string $url = null, bool $echo = false, ?array $post = null): array
{
    $tree = embedTree($root);

    $GLOBALS['lusterHarnessApp'] = $app;
    $_SERVER['REQUEST_METHOD']   = $post === null ? 'GET' : 'POST';
    $_SERVER['REQUEST_URI']      = '/' . $embed;
    $_SERVER['REMOTE_ADDR']      = '127.0.0.1';
    $_GET                        = [];
    $_POST                       = $post ?? [];

    return drawEmbedFrom($tree, $embed, $listing, $vars, $url, $echo);
}

/**
 * The temp folder drawEmbed() runs the embeds from, made the first time it's asked for.
 * Its storage/cache folder is where collective-stats.php keeps its file cache.
 */
function embedTree(string $root): string
{
    static $tree = null;
    if ($tree === null) {
        $tree = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_auth_embed_' . uniqid('', true);
        mkdir($tree . '/public/embed', 0777, true);
        mkdir($tree . '/storage/cache', 0777, true);
        mkdir($tree . '/vendor');
        mkdir($tree . '/config');
        file_put_contents($tree . '/vendor/autoload.php', "<?php\n");
        file_put_contents($tree . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($tree . '/bootstrap.php', "<?php\nreturn \$GLOBALS['lusterHarnessApp'];\n");
        mkdir($tree . '/sessions');
        foreach (glob($root . '/public/embed/*.php') ?: [] as $file) {
            copy($file, $tree . '/public/embed/' . basename($file));
        }

        // An embed starts the session, so it has to really be running, with what the
        // harness already put in it kept.
        $keep = $_SESSION ?? [];
        session_name('luster_session');
        session_save_path($tree . '/sessions');
        session_start();
        $_SESSION = $keep;

        register_shutdown_function(static function () use ($tree): void {
            session_write_close();
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) {
                $path->isDir() ? rmdir((string) $path) : unlink((string) $path);
            }
            rmdir($tree);
        });
    }

    return $tree;
}

/** drawEmbed()'s second half: the embed drawn from $tree, with the request already set up. */
function drawEmbedFrom(string $tree, string $embed, int $listing, array $vars, ?string $url, bool $echo): array
{
    if ($url !== null) {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        parse_str($query, $_GET);
        $_SERVER['REQUEST_URI'] = parse_url($url, PHP_URL_PATH) . '?' . $query;
    }

    // A form an embed handles ends in a redirect and exit(), so nothing after this
    // runs then: see the "embed_post" step.
    $drawn = (static function (string $lusterHarnessFile, int $luster_fanlisting_id, array $lusterHarnessVars, bool $lusterHarnessEcho): array {
        extract($lusterHarnessVars);
        $luster_return = !$lusterHarnessEcho;
        // The page's own error handler (one that hands every error on to PHP's) and
        // buffer level, to tell whether the embed left them as it found them.
        $lusterHarnessHandler = static fn(): bool => false;
        set_error_handler($lusterHarnessHandler);
        ob_start();
        $lusterHarnessLevel = ob_get_level();
        $html               = (string) require $lusterHarnessFile;
        $lusterHarnessKept  = ['buffer_level_kept' => ob_get_level() === $lusterHarnessLevel];
        $printed            = (string) ob_get_clean();
        $lusterHarnessNow   = set_error_handler(static fn(): bool => false);
        restore_error_handler();
        restore_error_handler();
        $lusterHarnessKept['handler_kept'] = $lusterHarnessNow === $lusterHarnessHandler;
        $out = [];
        foreach (get_defined_vars() as $name => $value) {
            // _lusterStatsListingId: which listing stats.php's numbers are for, which
            // page-data.php reads.
            if ((str_starts_with($name, 'luster_') || $name === '_lusterStatsListingId') && is_scalar($value)) {
                $out[$name] = $value;
            }
        }
        return ['html' => $html, 'printed' => $printed, 'vars' => $out] + $lusterHarnessKept;
    })($tree . '/public/embed/' . $embed . '.php', $listing, $vars, $echo);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST                     = [];

    return $drawn;
}

/**
 * What a browser sends back from the first form in $html, untouched: every named
 * input's value (a checkbox or radio only when checked), each textarea's text and
 * each select's chosen option (its first, when none is marked). Read the way PHP
 * reads a real post, so a name like entry_ids[] comes back as a list.
 *
 * @return array<string, mixed>
 */
function formFieldsFrom(string $html): array
{
    $doc      = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $form = $doc->getElementsByTagName('form')->item(0);
    if (!$form instanceof DOMElement) {
        throw new RuntimeException('There is no form to send.');
    }

    $sent = [];
    foreach ($form->getElementsByTagName('input') as $input) {
        $type = strtolower($input->getAttribute('type'));
        if ($input->getAttribute('name') === '' || in_array($type, ['submit', 'button', 'reset', 'image', 'file'], true)) {
            continue;
        }
        if (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked')) {
            continue;
        }
        $sent[] = [$input->getAttribute('name'), $input->getAttribute('value')];
    }
    foreach ($form->getElementsByTagName('textarea') as $textarea) {
        $sent[] = [$textarea->getAttribute('name'), $textarea->textContent];
    }
    foreach ($form->getElementsByTagName('select') as $select) {
        $chosen = null;
        foreach ($select->getElementsByTagName('option') as $option) {
            $chosen ??= $option->getAttribute('value');
            if ($option->hasAttribute('selected')) {
                $chosen = $option->getAttribute('value');
            }
        }
        $sent[] = [$select->getAttribute('name'), $chosen ?? ''];
    }

    $fields = [];
    parse_str(implode('&', array_map(static fn(array $pair): string => rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]), $sent)), $fields);

    return $fields;
}

function fileFrom(string $path, int $offset): string
{
    clearstatcache(true, $path);
    if (!is_file($path) || filesize($path) <= $offset) {
        return '';
    }
    return (string) file_get_contents($path, false, null, $offset);
}

$startingZone = date_default_timezone_get();

$results = [];

// A form an embed handles ends in a redirect and exit() ("embed_post"), which ends
// this run in the middle of its scenario. This reports that scenario, after every
// one before it, on the way out. Registered before drawEmbed() registers its own
// clean-up, so it runs first, while the session is still there.
$exitReport = null;
register_shutdown_function(static function () use (&$exitReport, &$results): void {
    if ($exitReport === null) {
        return;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $results[] = $exitReport();
    echo json_encode($results, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
});

foreach (json_decode((string) file_get_contents($scenarioFile), true, 512, JSON_THROW_ON_ERROR) as $s) {
    clearstatcache();
    $mailStart = is_file($mailFile) ? filesize($mailFile) : 0;
    $logStart  = is_file($logFile) ? filesize($logFile) : 0;

    date_default_timezone_set((string) ($s['php_zone'] ?? $startingZone));
    [$app, $pdo] = authFixture($root, $s);
    $layout = (string) $s['layout'];
    $_SESSION = ['lstr_admin_id' => 1, 'lstr_admin_username' => 'admin'];
    $session = $app->getSession();

    foreach ($s['members'] ?? [] as $m) {
        insertMember($pdo, $layout, $m);
    }

    $tokens = [];
    $ids    = [];
    $embeds = [];
    $redirect = null;
    $reads    = [];
    $mailAtRelease = [];
    $pdo->beforeStatement = static function (string $sql) use (&$mailAtRelease, $mailFile): void {
        if (str_contains($sql, 'RELEASE_LOCK')) {
            clearstatcache(true, $mailFile);
            $mailAtRelease[] = is_file($mailFile) ? filesize($mailFile) : 0;
        }
    };
    $baseHook = $pdo->beforeStatement;

    $post = static fn(array $body): Request => new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
    $error = null;
    $tallies = [];
    // The key the last bulk_preview step gave, for the next bulk_send, and every preview's
    // key in order (a bulk_send step's "preview" picks one by its number, from 0).
    $lastBulkKey = '';
    $bulkKeys    = [];
    $stepFlashes = [];
    // The lstr_flash_old:* values (what a form sent back with an error keeps), each step's
    // apart from its messages.
    $stepOldFlashes = [];
    $maxId = static fn(string $table): int => (int) $pdo->query("SELECT MAX(id) FROM {$table}")->fetchColumn();
    $kimIds = static function (array $names) use (&$ids): array {
        return array_map(static fn($n): string => (string) ($ids[$n] ?? $n), $names);
    };

    // What the scenario left behind, once its steps are done. A form an embed handles
    // ends in a redirect and exit() ("embed_post"), so that scenario is reported on
    // the way out instead, with exited = true.
    $finish = static function (bool $exited) use ($pdo, $app, $s, $layout, $mailFile, $logFile, $logStart, &$ids, &$error, &$tallies, &$stepFlashes, &$stepOldFlashes, &$embeds, &$reads, &$mailStart, &$mailAtRelease): array {
        $pdo->beforeStatement = null;
        // Only what the code did is traced, not reading the results here.
        $traced = $pdo->statements;
        $read = static fn(string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        // A scenario can drop a listing's member table, which then reads as null.
        $members = [];
        foreach ([1, 2] as $l) {
            try {
                $members[$l] = $read('SELECT * FROM ' . memberTable($layout, $l) . ' ORDER BY email');
            } catch (\PDOException $e) {
                if (!str_contains($e->getMessage(), 'no such table')) {
                    throw $e;
                }
                $members[$l] = null;
            }
        }
        $kim = [];
        foreach ($read('SELECT * FROM lstr_kim_members ORDER BY id') as $row) {
            $name       = array_search((int) $row['id'], $ids, true);
            $kim[$name !== false ? (string) $name : 'id' . $row['id']] = $row;
        }

        return [
            'error'          => $error,
            'members'        => $members,
            'last_updated'   => array_column($read('SELECT fanlisting_id, last_updated FROM lstr_fanlisting_settings ORDER BY fanlisting_id'), 'last_updated', 'fanlisting_id'),
            'saved_templates' => $read("SELECT fanlisting_id, type, enabled, subject, body FROM lstr_email_templates WHERE subject <> '' ORDER BY id"),
            'today'          => date('Y-m-d'),
            'kim'            => $kim,
            'kim_tokens'     => (int) $pdo->query('SELECT COUNT(*) FROM lstr_kim_password_resets')->fetchColumn(),
            'queue'          => $read('SELECT * FROM lstr_pending_updates ORDER BY id'),
            'link_checks'    => $read('SELECT listing_id, member_email, member_name, member_url FROM lstr_member_link_checks ORDER BY id'),
            'activity'       => array_column($read('SELECT action FROM lstr_activity_log ORDER BY id'), 'action'),
            'tallies'        => $tallies,
            'form_tokens'    => $read('SELECT member_email, allowed_action, used_at FROM lstr_member_form_sessions ORDER BY id'),
            'resets'         => $read('SELECT fanlisting_id, email FROM lstr_fan_password_resets ORDER BY id'),
            'collective_tokens' => $read('SELECT email, used_at FROM lstr_collective_update_tokens ORDER BY id'),
            'expiries'       => array_map(static fn(string $table): array => array_column($read("SELECT expires_at FROM {$table} ORDER BY id"), 'expires_at'), [
                'form_tokens'     => 'lstr_member_form_sessions',
                'fan_resets'      => 'lstr_fan_password_resets',
                'collective'      => 'lstr_collective_update_tokens',
                'kim_resets'      => 'lstr_kim_password_resets',
                'admin_resets'    => 'lstr_password_resets',
                'remember_tokens' => 'lstr_admin_remember_tokens',
            ]),
            'flashes'        => $stepFlashes,
            'old_flashes'    => $stepOldFlashes,
            'embeds'         => $embeds,
            'reads'          => $reads,
            'error_log'      => $read('SELECT level, message, source FROM lstr_error_log ORDER BY id'),
            'codes'          => $read('SELECT fanlisting_id, status FROM lstr_codes ORDER BY id'),
            'affiliates'     => $read('SELECT fanlisting_id, name FROM lstr_affiliates ORDER BY id'),
            'adoptions'      => $read('SELECT fanlisting_id, name FROM lstr_adoption_applications ORDER BY id'),
            'session_authed' => array_values(array_filter(array_keys($_SESSION), static fn($k): bool => str_contains((string) $k, 'authed') || str_contains((string) $k, 'kim_update_entries') || str_contains((string) $k, 'formtoken'))),
            'statements'     => $traced,
            'locks_held'     => $pdo->locksHeld,
            'lock_names'     => array_map(static fn(array $a): string => $app->getMemberAddressLock()->nameFor((int) $a[0], (string) $a[1]), $s['names_for'] ?? []),
            'mail_at_release' => array_map(static fn(int $size): int => $size - $mailStart, $mailAtRelease),
            'mail'           => fileFrom($mailFile, $mailStart),
            'log'            => fileFrom($logFile, $logStart),
            'exited'         => $exited,
            // FormGuard entries still in the session: a form shown and not used up yet.
            'form_entries'   => count((array) ($_SESSION[FormGuard::SESSION_KEY] ?? [])),
            // Each listing whose rules this visitor has agreed to, as the rules gate saves it.
            'rules_agreed'   => array_values(array_filter(array_keys($_SESSION), static fn($k): bool => str_starts_with((string) $k, 'lstr_rules_agreed_'))),
            'rate_limits'    => (int) $pdo->query('SELECT COUNT(*) FROM lstr_rate_limits')->fetchColumn(),
        ];
    };

    foreach ($s['steps'] ?? [] as $stepIndex => $step) {
        $listing = (int) ($step['listing'] ?? 1);
        $email   = (string) ($step['email'] ?? 'a@x.test');
        $body    = $step['post'] ?? [];
        // Each step stands for its own request, which starts knowing nothing about tables,
        // or about which add-ons are on, or whether the page has its script tag yet. A
        // "same_page" step is another embed on the page the last step drew.
        $app->getDatabase()->forgetTables();
        forgetAddons($app);
        if (empty($step['same_page'])) {
            forgetVisitorTag();
            forgetRulesGates();
            \Luster\Support\FormIds::forget();
        }
        try {
            switch ($step['do']) {
                // ---- Scripting ----
                case 'template':
                    // The same row the Emails page saves for a template.
                    $pdo->prepare('INSERT INTO lstr_email_templates (fanlisting_id, type, enabled, subject, body) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$step['scope'], $step['type'], $step['enabled'] ?? 1, $step['subject'] ?? '', $step['body'] ?? '']);
                    break;
                case 'contact_recipient':
                    $pdo->prepare('UPDATE lstr_fanlisting_settings SET contact_recipient = ? WHERE fanlisting_id = ?')->execute([$step['address'], $listing]);
                    break;
                case 'site_setting':
                    // A key set again takes the new value, as SiteSettingsRepo::set() does.
                    $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)
                        ON CONFLICT (setting_key) DO UPDATE SET setting_value = excluded.setting_value')->execute([$step['key'], $step['value']]);
                    break;
                case 'session_set':
                    // A value the session holds when the next embed draws, as an earlier
                    // request left it. An earlier "embed" step has to have started the
                    // session. A form's flash data (lstr_flash_*) needs "keep_flashes" too,
                    // or it's cleared after this step like every other step's.
                    $_SESSION[(string) $step['key']] = $step['value'];
                    break;
                case 'set_lock':
                    $pdo->lockAnswers[$app->getMemberAddressLock()->nameFor($listing, $email)] = $step['answer'] ?? 0;
                    break;
                case 'clear_lock_script':
                    $pdo->lockAnswers = [];
                    $pdo->oneLockAtATime = false;
                    break;
                case 'one_lock_at_a_time':
                    $pdo->oneLockAtATime = true;
                    break;
                case 'trace_from_here':
                    $pdo->statements = [];
                    clearstatcache(true, $mailFile);
                    $mailStart = is_file($mailFile) ? filesize($mailFile) : 0;
                    $mailAtRelease = [];
                    break;
                case 'before':
                    // Once, just before the next statement matching: stands for another request.
                    $pattern = (string) $step['match'];
                    $sql     = (string) $step['sql'];
                    $fired   = false;
                    $pdo->beforeStatement = static function (string $statement) use ($pattern, $sql, &$fired, $pdo, $baseHook): void {
                        $baseHook($statement);
                        if (!$fired && preg_match($pattern, $statement) === 1) {
                            $fired = true;
                            $pdo->quiet($sql);
                        }
                    };
                    break;
                case 'sql':
                    // Values go in as parameters ('params'), never in the SQL text.
                    if (isset($step['params'])) {
                        $pdo->quietWith((string) $step['sql'], (array) $step['params']);
                    } else {
                        $pdo->quiet((string) $step['sql']);
                    }
                    break;
                case 'read':
                    $reads[] = $pdo->query((string) $step['sql'])->fetchAll(PDO::FETCH_ASSOC);
                    break;
                case 'collective_stats_cache':
                    // collective-stats.php's file cache as an earlier visit left it: "cache" is its
                    // JSON, written now, so a run with $luster_cache_ttl reads it back.
                    file_put_contents(embedTree($root) . '/storage/cache/collective_stats.json', json_encode($step['cache'], JSON_THROW_ON_ERROR));
                    break;
                case 'read_collective_stats_cache':
                    $cacheFile = embedTree($root) . '/storage/cache/collective_stats.json';
                    $reads[]   = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
                    break;
                case 'bridge':
                    // An old-script bridge's include, as its wrapper file runs it: CompatBridge::run()
                    // on this fixture's embeds (LUSTER_PATH is the embed tree), its exports handed
                    // to the page over what it had. "page" is the page's variables; "carry" starts
                    // from the last embed's values.
                    defined('LUSTER_PATH') || define('LUSTER_PATH', embedTree($root));
                    $GLOBALS['lusterHarnessApp'] = $app;
                    $bridgePage = $step['page'] ?? [];
                    if (!empty($step['carry']) && $embeds !== []) {
                        $bridgePage = array_merge(end($embeds)['vars'], $bridgePage);
                    }
                    $bridged  = \Luster\Support\CompatBridge::run((string) $step['set'], (string) $step['file'], $bridgePage);
                    $embeds[] = ['html' => $bridged['html'], 'printed' => '', 'vars' => array_merge($bridgePage, array_filter($bridged['exports'], 'is_scalar'))];
                    break;
                case 'tree_bootstrap':
                    // The embed tree's bootstrap.php swapped: "php" is its new code (a config that
                    // warns, or one that throws). Without "php", the harness's own goes back.
                    file_put_contents(embedTree($root) . '/bootstrap.php', $step['php'] ?? "<?php\nreturn \$GLOBALS['lusterHarnessApp'];\n");
                    break;
                case 'collective_stats_preview':
                    // Collective -> Templates' Preview of a collective stats template, on this fixture.
                    $previewStats = new ReflectionMethod(\Luster\Controllers\Admin\SettingsController::class, 'coltplPreviewStats');
                    $reads[]      = (string) $previewStats->invoke(new \Luster\Controllers\Admin\SettingsController($app), (string) $step['template'], $app->getDatabase(), $app->getConfig());
                    break;
                case 'kim_preview':
                    // Collective -> Templates' Preview of a KIM template: "method" is the
                    // coltplPreviewKim* one (SignupForm, UpdateForm, ResetForm, ListOverview,
                    // ListSubject, ListGrouped).
                    $previewKim = new ReflectionMethod(\Luster\Controllers\Admin\SettingsController::class, 'coltplPreviewKim' . $step['method']);
                    $reads[]    = (string) $previewKim->invoke(new \Luster\Controllers\Admin\SettingsController($app), (string) $step['template'], $app->getConfig());
                    break;
                case 'finish_setup':
                    (new ListingController($app))->finishSetup($post([]), ['id' => (string) $listing]);
                    break;
                case 'drop_member_table':
                    $pdo->quiet('DROP TABLE ' . memberTable($layout, $listing));
                    break;
                case 'blank_member_table':
                    $pdo->quiet($layout === 'owned'
                        ? 'UPDATE owned SET dbtable = \'\' WHERE listingid = ' . $listing
                        : 'UPDATE enth_fanlistings SET dbprefix = \'\' WHERE id = ' . $listing);
                    break;
                case 'set_password':
                    $pdo->quiet('UPDATE ' . memberTable($layout, $listing) . ' SET password = ' . $pdo->quote(cheapHash((string) $step['password'])) . ' WHERE email = ' . $pdo->quote($email));
                    break;
                case 'fail_on':
                    $pdo->failOn = $step['regex'] ?? null;
                    break;
                case 'fail_on_after':
                    // Lets this many matching statements through, then fails the next one,
                    // or every one after that with keep_failing.
                    $pattern   = (string) $step['regex'];
                    $letThrough = (int) $step['let_through'];
                    $keepFailing = !empty($step['keep_failing']);
                    $pdo->failWhen = static function (string $sql) use ($pattern, &$letThrough, $keepFailing): bool {
                        if (preg_match($pattern, $sql) !== 1) {
                            return false;
                        }
                        return $keepFailing ? $letThrough-- <= 0 : $letThrough-- === 0;
                    };
                    break;
                case 'fail_after':
                    // Fails the next statement matching regex once one matching seen has run,
                    // or every one after that with keep_failing.
                    $seenPattern = (string) $step['seen'];
                    $failPattern = (string) $step['regex'];
                    $keepGoing   = !empty($step['keep_failing']);
                    $seen        = false;
                    $failedOnce  = false;
                    $pdo->failWhen = static function (string $sql) use ($seenPattern, $failPattern, $keepGoing, &$seen, &$failedOnce): bool {
                        if (!$seen) {
                            $seen = preg_match($seenPattern, $sql) === 1;
                            return false;
                        }
                        if (preg_match($failPattern, $sql) !== 1 || ($failedOnce && !$keepGoing)) {
                            return false;
                        }
                        $failedOnce = true;
                        return true;
                    };
                    break;
                case 'db_clock':
                    // The database's clock moves on to this time and stays there.
                    $pdo->sqliteCreateFunction('NOW', static fn(): string => (string) $step['at']);
                    break;
                case 'php_zone':
                    // Stands for a request coming in another way, like an embed vs public/index.php.
                    date_default_timezone_set((string) $step['zone']);
                    break;
                case 'insert_member':
                    insertMember($pdo, $layout, $step['member']);
                    break;
                case 'queue':
                    // Sent just now unless a step says otherwise. changes_raw is for what isn't good JSON.
                    $pdo->prepare('INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, submitted_at) VALUES (?, ?, ?, ?)')
                        ->execute([$listing, $email, $step['changes_raw'] ?? json_encode($step['changes']), $step['submitted_at'] ?? date('Y-m-d H:i:s')]);
                    $ids[$step['as'] ?? 'queued'] = $maxId('lstr_pending_updates');
                    if (isset($step['review_state'])) {
                        $pdo->prepare('UPDATE lstr_pending_updates SET review_state = ? WHERE id = ?')->execute([$step['review_state'], $ids[$step['as'] ?? 'queued']]);
                    }
                    break;
                case 'touch':
                    (new \Luster\Repositories\ListingSettingsRepo($app->getDatabase()))->touchLastUpdated($listing);
                    break;
                case 'fail_commit':
                    $pdo->failCommit = true;
                    break;
                case 'survives_rollback':
                    $pdo->survivesRollback = (string) $step['sql'];
                    break;
                case 'no_transactions':
                    // Behaves like a MyISAM member table: every statement saves at once, and nothing rolls back.
                    $pdo->noTransactions = true;
                    break;
                case 'fail_rollback':
                    // rollBack() throws and takes nothing back, so the transaction stays open.
                    $pdo->failRollBack = true;
                    break;
                case 'open_transaction':
                    $pdo->beginTransaction();
                    break;
                case 'connection_ends':
                    // What the server does when a request ends with a transaction still open.
                    $pdo->failRollBack = false;
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    break;

                // ---- A session as sign-in leaves it, without the slow hash ----
                case 'signed_in':
                    $hash = (string) $pdo->query('SELECT password FROM ' . memberTable($layout, $listing) . ' WHERE email = ' . $pdo->quote($email))->fetchColumn();
                    MemberSignIn::remember($session, $listing, $email, $hash);
                    $service = new MemberFormSessionService(new MemberFormSessionRepo($app->getDatabase()));
                    $tokens['update'] = $service->issue($listing, $email, 'update', MemberSignIn::stamp($hash));
                    $tokens['delete'] = $service->issue($listing, $email, 'delete', MemberSignIn::stamp($hash));
                    break;
                case 'lose_session':
                    MemberSignIn::forget($session, $listing);
                    break;
                case 'drop_stamp':
                    $session->remove('lstr_update_authed_stamp_' . $listing);
                    break;

                // ---- Update ----
                case 'sign_in':
                    (new UpdateController($app))->signIn($post(['email' => $email, 'password' => $step['password'] ?? 'a-password-1', '_luster_embed_form' => 'm1']), ['id' => (string) $listing]);
                    $tokens['update'] = $session->get(MemberSignIn::FORM_TOKEN_UPDATE . $listing);
                    $tokens['delete'] = $session->get(MemberSignIn::FORM_TOKEN_DELETE . $listing);
                    break;
                case 'submit':
                    if (!empty($step['use_token'])) {
                        $action = ($body['delete_membership'] ?? '') === '1' ? 'delete' : 'update';
                        $body['_form_token_' . $action] = (string) $tokens[$action];
                    }
                    // Field name => which real token to put in it, for tokens in the wrong place.
                    foreach ($step['tokens_in'] ?? [] as $field => $kind) {
                        $body[$field] = (string) $tokens[$kind];
                    }
                    (new UpdateController($app))->submit($post($body + ['_luster_embed_form' => 'm1']), ['id' => (string) $listing]);
                    break;

                // ---- Removal ----
                case 'remove':
                    MemberRemoval::for($app)->remove($listing, dbprefixOf($layout, $listing), $email);
                    break;
                case 'admin_delete':
                    (new MemberController($app))->deleteMember($post(['member_email' => $email]), ['id' => (string) $listing]);
                    break;
                case 'admin_reject':
                    (new MemberController($app))->reject($post(['member_email' => $email]), ['id' => (string) $listing]);
                    break;
                // The admin's own emails to members, each with its own token list.
                case 'admin_email_member':
                    (new MemberController($app))->emailMemberSend($post(['member_email' => $email, 'subject_suffix' => (string) $step['subject'], 'body' => (string) $step['body']]), ['id' => (string) $listing]);
                    break;
                case 'admin_email_selected':
                    (new MemberController($app))->emailSelectedSend($post(['emails' => [$email], 'subject' => (string) $step['subject'], 'body' => (string) $step['body']]), ['id' => (string) $listing]);
                    break;
                case 'admin_bulk_email':
                    // The way the owner sends: the preview page, then its Send with the key it gave.
                    $bulkFields = ['listing_id' => (string) $listing, 'subject' => (string) $step['subject'], 'body' => (string) $step['body']];
                    $bulkPreview = (new BulkEmailController($app))->preview($post($bulkFields), [])->getBody();
                    preg_match('/name="send_key" value="([0-9a-f]+)"/', $bulkPreview, $bulkKey);
                    (new BulkEmailController($app))->send($post($bulkFields + ['send_key' => $bulkKey[1] ?? '']), []);
                    break;
                // Bulk Email one page at a time, each kept in the tallies: the preview page (and the
                // key it gave), Send (with that key unless the step gives a send_key, or a preview's
                // number), Edit, and the composer.
                case 'bulk_preview':
                    $bulkFields = ['listing_id' => (string) ($step['listing_id'] ?? $listing), 'subject' => (string) $step['subject'], 'body' => (string) $step['body']];
                    $page = (new BulkEmailController($app))->preview($post($bulkFields), []);
                    preg_match('/name="send_key" value="([0-9a-f]+)"/', $page->getBody(), $bulkKey);
                    $lastBulkKey = $bulkKey[1] ?? '';
                    $bulkKeys[]  = $lastBulkKey;
                    $tallies[] = ['preview' => $page->getBody(), 'redirect' => $page->getRedirectUrl(), 'key' => $lastBulkKey];
                    break;
                case 'bulk_send':
                    $bulkFields = ['listing_id' => (string) ($step['listing_id'] ?? $listing), 'subject' => (string) $step['subject'], 'body' => (string) $step['body']];
                    // fail_for: addresses that fail. count_only: count deliveries instead of mailing
                    // (a 500-recipient send). Either way, the first delivery records whether the
                    // session was already written out and whether its file still had the key.
                    $failFor   = (array) ($step['fail_for'] ?? []);
                    $countOnly = !empty($step['count_only']);
                    $sendKey   = (string) ($step['send_key'] ?? (isset($step['preview']) ? $bulkKeys[(int) $step['preview']] : $lastBulkKey));
                    $delivered = 0;
                    $atFirst   = null;
                    $deliver = static function (string $to, string $name, string $subject, string $body) use ($app, $failFor, $countOnly, $sendKey, &$delivered, &$atFirst): void {
                        if ($atFirst === null) {
                            $file    = session_save_path() . '/sess_' . session_id();
                            $atFirst = [
                                'session_open' => session_status() === PHP_SESSION_ACTIVE,
                                'file_has_key' => session_id() !== '' && is_file($file) && str_contains((string) file_get_contents($file), $sendKey),
                            ];
                        }
                        if (in_array($to, $failFor, true)) {
                            throw new \RuntimeException('Refused by the test');
                        }
                        $delivered++;
                        if (!$countOnly) {
                            (new \Luster\Core\Mailer($app->getConfig()))->send($to, $name, $subject, $body);
                        }
                    };
                    $page = (new BulkEmailController($app, $deliver))->send($post($bulkFields + ['send_key' => $sendKey]), []);
                    // A preview sent back (the recipients changed) gives the next Send its new key.
                    if (preg_match('/name="send_key" value="([0-9a-f]+)"/', $page->getBody(), $bulkKey) === 1) {
                        $lastBulkKey = $bulkKey[1];
                    }
                    $tallies[] = ['result' => $page->getBody(), 'redirect' => $page->getRedirectUrl(), 'delivered' => $delivered, 'at_first' => $atFirst];
                    break;
                case 'start_session':
                    // A real session (files on disk) for the steps after, keeping what's in it.
                    if (session_status() !== PHP_SESSION_ACTIVE) {
                        $sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_harness_sess_' . uniqid('', true);
                        mkdir($sessionDir);
                        $keep = $_SESSION ?? [];
                        session_name('luster_session');
                        session_save_path($sessionDir);
                        session_start();
                        $_SESSION = $keep;
                        register_shutdown_function(static function () use ($sessionDir): void {
                            if (session_status() === PHP_SESSION_ACTIVE) {
                                session_write_close();
                            }
                            foreach (glob($sessionDir . '/*') ?: [] as $file) {
                                unlink($file);
                            }
                            rmdir($sessionDir);
                        });
                    }
                    break;
                case 'next_request':
                    // The end of one request and the start of the next: the session is written out
                    // if it's still open, its file is read (Windows can't read a session file while
                    // it's open), and the session is read back from it. Tallies whether the file
                    // held the last preview's key.
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_write_close();
                    }
                    $sessionFile = session_save_path() . '/sess_' . session_id();
                    $tallies[] = ['file_has_key' => $lastBulkKey !== '' && is_file($sessionFile) && str_contains((string) file_get_contents($sessionFile), $lastBulkKey)];
                    session_start();
                    break;
                case 'age_bulk_previews':
                    // Makes every open Bulk Email preview this many seconds older.
                    foreach ($_SESSION['lstr_bulk_previews'] ?? [] as $previewKey => $preview) {
                        $_SESSION['lstr_bulk_previews'][$previewKey]['time'] = (int) $preview['time'] - (int) $step['seconds'];
                    }
                    break;
                case 'bulk_edit':
                    $page = (new BulkEmailController($app))->edit($post(['listing_id' => (string) ($step['listing_id'] ?? $listing), 'subject' => (string) $step['subject'], 'body' => (string) $step['body']]), []);
                    $tallies[] = ['redirect' => $page->getRedirectUrl()];
                    break;
                case 'bulk_composer_page':
                    $tallies[] = ['page' => (new EmailsController($app))->index(new Request(['tab' => 'bulk'], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []), [])->getBody()];
                    break;
                case 'bulk':
                    (new MemberController($app))->bulk($post(['bulk_action' => $step['action'], 'emails' => [$email]]), ['id' => (string) $listing]);
                    break;
                case 'merge':
                    (new MemberController($app))->merge($post(['member_email' => $step['primary'], 'duplicate_email' => $email]), ['id' => (string) $listing]);
                    break;
                case 'pending_reject':
                    (new MemberController($app))->pendingBulk($post(['action' => 'reject', 'items' => [$listing . ':' . $email]]), []);
                    break;

                case 'bulk_recipients':
                    // What {listing_email} will say in a bulk email to this listing's members.
                    $tallies[] = array_column(BulkEmailAudience::for($app)->collect($listing)['recipients'], 'listing_email');
                    break;

                // ---- The other public forms that tell the owner something ----
                case 'contact':
                    (new ContactController($app))->listingSubmit($post($body + ReadyForm::fields($app->getDatabase(), 'contact_listing', (int) $listing) + ['_luster_embed_form' => 'm1', 'name' => 'Contact Fan', 'email' => $email, 'subject' => 'A question', 'message' => 'Hello there', 'captcha_answer' => '7']), ['id' => (string) $listing]);
                    break;
                case 'contact_collective':
                    (new ContactController($app))->collectiveSubmit($post($body + ReadyForm::fields($app->getDatabase(), 'contact_collective', 0) + ['_luster_embed_form' => 'm1', 'name' => 'Contact Fan', 'email' => $email, 'subject' => 'A question', 'message' => 'Hello there', 'captcha_answer' => '7']), []);
                    break;
                case 'affiliate':
                    (new AffiliateApplyController($app))->submit($post($body + ReadyForm::fields($app->getDatabase(), 'affiliate_apply', (int) $listing) + ['_luster_embed_form' => 'm1', 'name' => 'Aff Site', 'url' => 'https://aff.test/', 'email' => $email, 'message' => '', 'captcha_answer' => '7']), ['id' => (string) $listing]);
                    break;
                case 'affiliate_collective':
                    (new AffiliateApplyController($app))->collectiveSubmit($post($body + ReadyForm::fields($app->getDatabase(), 'affiliate_apply', 0) + ['_luster_embed_form' => 'm1', 'name' => 'Aff Site', 'url' => 'https://aff.test/', 'email' => $email, 'message' => '', 'captcha_answer' => '7']), []);
                    break;
                case 'adopt':
                    (new AdoptPublicController($app))->submit($post($body + ReadyForm::fields($app->getDatabase(), 'adopt', (int) $listing) + ['_luster_embed_form' => 'm1', 'name' => 'Adopter', 'email' => $email, 'url' => '', 'message' => '', 'captcha_answer' => '7']), ['id' => (string) $listing]);
                    break;
                case 'adopt_collective':
                    (new AdoptPublicController($app))->collectiveSubmit($post($body + ReadyForm::fields($app->getDatabase(), 'adopt', 0) + ['_luster_embed_form' => 'm1', 'listing_id' => (string) $listing, 'name' => 'Adopter', 'email' => $email, 'url' => '', 'message' => '', 'captcha_answer' => '7']), []);
                    break;
                // The owner approving the newest affiliate application or code, which
                // emails whoever sent it.
                case 'affiliate_approve':
                    (new AffiliateController($app))->approve($post([]), ['id' => (string) $maxId('lstr_affiliates')]);
                    break;
                case 'affiliate_reject':
                    (new AffiliateController($app))->reject($post([]), ['id' => (string) $maxId('lstr_affiliates')]);
                    break;
                // The owner deciding the newest adoption application, which emails the applicant.
                case 'adoption_approve':
                    (new AdoptionAdminController($app))->approve($post(['_csrf' => $app->getCSRF()->token()]), ['id' => (string) $maxId('lstr_adoption_applications')]);
                    break;
                case 'adoption_reject':
                    (new AdoptionAdminController($app))->reject($post(['_csrf' => $app->getCSRF()->token()]), ['id' => (string) $maxId('lstr_adoption_applications')]);
                    break;
                case 'code_approve':
                    (new GlobalCodesController($app))->approve($post([]), ['id' => (string) $maxId('lstr_codes')]);
                    break;
                case 'codes':
                    // $listing 0 is the collective's form. A small real image stands in for the
                    // upload, and upload-function-stand-ins.php lets it through without a real one.
                    $image = tempnam(sys_get_temp_dir(), 'lstr_code_');
                    file_put_contents($image, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M/AAAMGBgGAk7lT3gAAAABJRU5ErkJggg=='));
                    try {
                        (new CodesSubmitController($app))->submit(
                            new Request([], $body + ReadyForm::fields($app->getDatabase(), 'code_submit', (int) $listing) + ['_luster_embed_form' => 'm1', 'submitter_name' => 'Code Donor', 'submitter_email' => $email, 'submitter_url' => 'https://donor.test/', 'captcha' => '7'],
                                ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'],
                                ['code_image' => ['name' => 'code.png', 'type' => 'image/png', 'tmp_name' => $image, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($image)]],
                                []),
                            ['id' => (string) $listing],
                        );
                    } finally {
                        unlink($image);
                    }
                    break;

                // ---- Admin edits and adds, public joins ----
                case 'edit':
                    (new MemberController($app))->edit($post($body + ['member_email' => $email, 'email' => $email, 'name' => 'A Fan', 'country' => 'Canada', 'url' => '', 'showurl' => '1']), ['id' => (string) $listing]);
                    break;
                case 'add':
                    (new MemberController($app))->add($post($body + ['listing_id' => (string) $listing, 'email' => $email, 'name' => 'Added Fan', 'url' => '', 'country' => 'Canada', 'showurl' => '1', 'status' => 'approved', 'email_fan' => '0']), []);
                    break;
                case 'join':
                    (new JoinController($app))->submit($post($body + ReadyForm::fields($app->getDatabase(), 'join', (int) $listing) + ['_luster_embed_form' => 'm1', 'name' => 'Joined Fan', 'email' => $email, 'url' => '', 'country' => 'Canada', 'captcha_answer' => '7', 'password' => '', 'password_confirm' => '']), ['id' => (string) $listing]);
                    break;

                // ---- The queue ----
                case 'approve':
                    (new PendingUpdateController($app))->approve($post([]), ['id' => (string) ($ids[$step['id'] ?? 'queued'] ?? 0)]);
                    break;
                case 'approve_all':
                    (new PendingUpdateController($app))->approveAll($post(['_listing_id' => (string) $listing]), []);
                    break;
                case 'bulk_approve':
                    (new PendingUpdateController($app))->bulk($post(['bulk_action' => 'approve', 'ids' => array_map(static fn($n): string => (string) $ids[$n], $step['ids'])]), []);
                    break;
                case 'approve_overview':
                    (new MemberController($app))->approveAllOverview($post([]), []);
                    break;
                case 'apply_all':
                    // The routine itself, for what it counts, which the controllers only summarise.
                    $tallies[] = QueuedUpdateApplier::for($app)->applyAll(array_map(static fn($n): int => (int) $ids[$n], $step['ids']), false);
                    break;
                case 'reject':
                    (new PendingUpdateController($app))->reject($post([]), ['id' => (string) ($ids[$step['id'] ?? 'queued'] ?? 0)]);
                    break;
                case 'bulk_reject':
                    (new PendingUpdateController($app))->bulk($post(['bulk_action' => 'reject', 'ids' => array_map(static fn($n): string => (string) $ids[$n], $step['ids'])]), []);
                    break;

                // ---- Admin sign-ins and resets ----
                case 'admin_user':
                    $pdo->prepare('INSERT INTO lstr_admin_users (id, username, email, password) VALUES (1, ?, ?, ?)')
                        ->execute(['star', 'star@x.test', cheapHash('admin-password-1')]);
                    break;
                case 'admin_login':
                    (new AuthController($app))->login($post(['username' => 'star', 'password' => 'admin-password-1', 'remember_me' => '1']), []);
                    break;
                case 'admin_forgot':
                    (new AuthController($app))->forgot($post(['identifier' => 'star']), []);
                    break;
                case 'admin_remember_token':
                    $raw = bin2hex(random_bytes(32));
                    $pdo->prepare('INSERT INTO lstr_admin_remember_tokens (admin_user_id, token_hash, expires_at) VALUES (1, ?, ?)')
                        ->execute([hash('sha256', $raw), $step['expires_at']]);
                    $tokens['remember'] = $raw;
                    break;
                case 'admin_remembered':
                    // A new visit: no session, just the cookie.
                    $session->remove('lstr_admin_id');
                    $_COOKIE['lstr_remember'] = '1:' . $tokens['remember'];
                    (new AuthMiddleware($session, '/admin/login', [], $app->getDatabase()))
                        ->process(new Request([], [], ['REQUEST_URI' => '/admin', 'REQUEST_METHOD' => 'GET'], [], []));
                    break;

                // ---- Resets and Collective Update ----
                case 'reset_request':
                    (new ResetController($app))->submit($post($body + ['email' => $email, '_luster_embed_form' => 'm1']), ['id' => (string) $listing]);
                    break;
                case 'reset_token':
                    $raw = bin2hex(random_bytes(32));
                    (new FanPasswordResetRepo($app->getDatabase()))->create($listing, $email, hash('sha256', $raw), (new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s'));
                    $tokens['reset'] = $raw;
                    break;
                case 'reset_confirm':
                    (new ResetController($app))->submitConfirm($post(['token' => $tokens['reset'], 'new_password' => $step['password'], 'new_password_confirm' => $step['password'], '_luster_embed_form' => 'm1']), ['id' => (string) $listing]);
                    break;
                case 'collective_token':
                    $tokens['collective'] = (new CollectiveUpdateTokenRepo($app->getDatabase()))->create($email);
                    break;
                case 'collective_request':
                    $session->set('lstr_embed_return_to', (string) $step['return_to']);
                    (new CollectiveUpdateController($app))->request($post(['email' => $email] + $body));
                    break;
                case 'collective':
                    $session->set('lstr_embed_return_to', 'https://fans.test/update.php');
                    $redirect = (new CollectiveUpdateController($app))->submit($post($body + ['_cu_token' => $tokens['collective']]))->getRedirectUrl();
                    break;

                // ---- Embeds, drawn as a site owner's page would ----
                case 'embed':
                    // "vars" are the host page's $luster_* values going in, as an earlier embed
                    // on the same page would leave them; the result has them coming out.
                    // "follow" lands where the last step redirected; "collective_link" opens the
                    // emailed link; "kim_reset_link" opens the KIM reset link the last
                    // "kim_reset_token" or "use_mailed_link" step left; "url" opens that
                    // address, as a link on the page would. "echo" lets it print, as a page
                    // without $luster_return does. "posted" draws it in a POST request, as
                    // when another form on the page was sent (an embed with no form of its
                    // own just draws itself).
                    $url = null;
                    if (!empty($step['follow'])) {
                        $url = $redirect ?? throw new RuntimeException('No redirect to follow.');
                    } elseif (!empty($step['collective_link'])) {
                        $url = 'https://fans.test/update.php?_luster_cu_token=' . urlencode($tokens['collective']);
                    } elseif (!empty($step['kim_reset_link'])) {
                        $url = 'https://fans.test/kim-reset.php?token=' . urlencode($tokens['kim_reset']);
                    } elseif (!empty($step['url'])) {
                        $url = (string) $step['url'];
                    }
                    // "carry" starts from the last embed's values, as the next include on the
                    // same page would. "display_errors" shows PHP's warnings in the page while
                    // it draws, as a host with display_errors on does.
                    $vars = $step['vars'] ?? [];
                    if (!empty($step['carry']) && $embeds !== []) {
                        $carried = end($embeds)['vars'];
                        unset($carried['luster_fanlisting_id'], $carried['luster_return']);
                        $vars = array_merge($carried, $vars);
                    }
                    $displayErrors = (string) ini_get('display_errors');
                    if (!empty($step['display_errors'])) {
                        ini_set('display_errors', '1');
                    }
                    try {
                        $embeds[] = drawEmbed($app, $root, (string) $step['embed'], $listing, $vars, $url, !empty($step['echo']), !empty($step['posted']) ? [] : null);
                    } finally {
                        ini_set('display_errors', $displayErrors);
                    }
                    break;
                case 'embed_post':
                    // A fan sending the form the last "embed" step drew, a minute later and
                    // with its question's answer known (as ReadyForm does): its token, its
                    // entry and its question are the ones the embed really made. "post" is
                    // what the fan typed. An embed that handles the form ends in a redirect
                    // and exit(), so this has to be the scenario's last step: $exitReport
                    // reports it on the way out.
                    if ($stepIndex !== array_key_last($s['steps'])) {
                        throw new RuntimeException('embed_post has to be the last step.');
                    }
                    $drawnForm = end($embeds);
                    $fields    = formFieldsFrom(is_array($drawnForm) ? $drawnForm['html'] . $drawnForm['printed'] : '');
                    $formId    = (string) ($fields[FormGuard::ID_FIELD] ?? '');
                    if (is_array($_SESSION[FormGuard::SESSION_KEY][$formId] ?? null)) {
                        $_SESSION[FormGuard::SESSION_KEY][$formId]['at'] -= 60;
                        FormGuard::keepAnswer($formId, ['7']);
                    }
                    $exitReport = static function () use ($finish, &$stepFlashes, &$stepOldFlashes): array {
                        // The step that exited never reached the end of the loop, where
                        // its messages would have been read.
                        $flashes = [];
                        $old     = [];
                        foreach ($_SESSION as $key => $value) {
                            if (str_starts_with((string) $key, 'lstr_flash_')) {
                                if (str_contains((string) $key, 'old')) {
                                    $old[(string) $key] = $value;
                                } else {
                                    $flashes[(string) $key] = $value;
                                }
                            }
                        }
                        $stepFlashes[]    = $flashes;
                        $stepOldFlashes[] = $old;
                        return $finish(true);
                    };
                    $typed      = array_map(static fn($value) => is_array($value) ? $value : (string) $value, $body);
                    $embeds[]   = drawEmbed($app, $root, (string) $step['embed'], $listing, $step['vars'] ?? [], null, false, array_merge($fields, $typed));
                    $exitReport = null;
                    break;

                // ---- Add-ons ----
                case 'addon_off':
                    // Disable on the Add-ons page: only the add-on's lstr_addons row goes.
                    $pdo->prepare('DELETE FROM lstr_addons WHERE addon_key = ?')->execute([(string) $step['key']]);
                    break;
                case 'addon_on':
                    $pdo->prepare('INSERT INTO lstr_addons (addon_key) VALUES (?)')->execute([(string) $step['key']]);
                    break;
                case 'rules_agree':
                    // The rules gate's "I agree", sent straight to its controller. "back_to" is
                    // the page address the join snippet's own gate hands it; a later "follow"
                    // lands where it sent the fan.
                    $redirect = (new RulesPublicController($app))
                        ->agree($post(['agree' => '1']), ['id' => (string) $listing], (string) ($step['back_to'] ?? ''))
                        ->getRedirectUrl();
                    break;

                // ---- KIM ----
                case 'kim_entry':
                    $pdo->prepare('INSERT INTO lstr_kim_members (fanlisting_id, name, email, url, password, pending) VALUES (?, ?, ?, ?, ?, ?)')
                        ->execute([$listing, $step['name'] ?? 'A Fan', $email, $step['url'] ?? '', cheapHash((string) $step['password']), !empty($step['pending']) ? 1 : 0]);
                    $ids[(string) $step['as']] = $maxId('lstr_kim_members');
                    break;
                case 'kim_entry_sql':
                    // {id} and {other} are entries by name.
                    $pdo->quiet(str_replace(array_map(static fn($n): string => '{' . $n . '}', array_keys($ids)), array_map('strval', array_values($ids)), (string) $step['sql']));
                    break;
                case 'kim_before':
                    $pattern = (string) $step['match'];
                    $sql     = str_replace(array_map(static fn($n): string => '{' . $n . '}', array_keys($ids)), array_map('strval', array_values($ids)), (string) $step['sql']);
                    $fired   = false;
                    $pdo->beforeStatement = static function (string $statement) use ($pattern, $sql, &$fired, $pdo, $baseHook): void {
                        $baseHook($statement);
                        if (!$fired && preg_match($pattern, $statement) === 1) {
                            $fired = true;
                            $pdo->quiet($sql);
                        }
                    };
                    break;
                case 'kim_sign_in':
                    (new KimUpdateController($app))->submitSignIn($post(['email' => $email, 'password' => $step['password']] + $body), []);
                    break;
                case 'kim_save':
                    $body['entry_ids']  = $kimIds($step['entries'] ?? []);
                    $body['remove_ids'] = $kimIds($step['removes'] ?? []);
                    (new KimUpdateController($app))->submitSave($post($body), []);
                    break;
                case 'kim_session_only_old_style':
                    // A sign-in from before the entries were remembered.
                    $session->set(KimSignIn::EMAIL_KEY, $email);
                    break;
                case 'kim_reset_token':
                    $raw = bin2hex(random_bytes(32));
                    (new KimPasswordResetRepo($app->getDatabase()))->create((int) $ids[$step['entry']], hash('sha256', $raw), (new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s'));
                    $tokens['kim_reset'] = $raw;
                    break;
                case 'kim_reset_confirm':
                    (new KimResetController($app))->submitConfirm($post(['token' => $tokens['kim_reset'], 'new_password' => $step['password'], 'new_password_confirm' => $step['password']]), []);
                    break;
                case 'kim_reset_request':
                    if (isset($step['return_to'])) {
                        $session->set('lstr_embed_return_to', (string) $step['return_to']);
                    }
                    (new KimResetController($app))->submit($post(['email' => $email] + $body), []);
                    break;
                // ---- Approvals ----
                case 'member_approve':
                    (new MemberController($app))->approve($post(['member_email' => $email]), ['id' => (string) $listing]);
                    break;
                case 'member_approve_all':
                    (new MemberController($app))->approveAllPending($post([]), ['id' => (string) $listing]);
                    break;
                case 'pending_approve':
                    (new MemberController($app))->pendingBulk($post(['action' => 'approve', 'items' => $step['items'] ?? [$listing . ':' . $email]]), []);
                    break;
                case 'kim_approve':
                    (new KimAdminController($app))->approve($post([]), ['id' => (string) $ids[$step['entry']]]);
                    break;
                case 'kim_bulk':
                    (new KimAdminController($app))->bulk($post(['bulk_action' => 'approve', 'ids' => [(string) $ids[$step['entry']]]]), ['fid' => (string) $listing, 'id' => (string) $listing]);
                    break;
                case 'kim_bulk_global':
                    (new KimAdminController($app))->bulkGlobal($post(['bulk_action' => 'approve', 'ids' => [(string) $ids[$step['entry']]]]), []);
                    break;
                case 'kim_add':
                    (new KimAdminController($app))->add($post($body + ['name' => 'Added Fan', 'email' => $email, 'url' => '', 'fanlisting_id' => (string) $listing, 'approve_now' => '1']), []);
                    $ids['added'] = $maxId('lstr_kim_members');
                    break;
                case 'use_mailed_link':
                    // The link in the newest email, as if the fan clicked it. Only a token in
                    // the query reaches the server, so one after a # gets nothing here either.
                    $mailedText = str_replace('=3D', '=', str_replace(["=\r\n", "=\n"], '', fileFrom($mailFile, $mailStart)));
                    preg_match_all('#https?://[^\s<>"]*token=[^\s<>"]*#', $mailedText, $mailedLinks);
                    parse_str((string) parse_url((string) end($mailedLinks[0]), PHP_URL_QUERY), $clicked);
                    $tokens['reset'] = $tokens['kim_reset'] = (string) ($clicked['token'] ?? '');
                    break;
                case 'save_emails_page_unchanged':
                    // What a browser sends back when nobody touched the box: the words the
                    // Emails page filled it with, in a form's line endings.
                    $pdo->quiet('CREATE UNIQUE INDEX IF NOT EXISTS one_template_a_scope ON lstr_email_templates (fanlisting_id, type)');
                    $pdo->upsertKey = 'fanlisting_id, type';
                    $wording = $step['scope'] === 'collective'
                        ? [EmailTemplateRepo::collectiveDefaultSubject($step['type']), EmailTemplateRepo::collectiveDefaultBody($step['type'])]
                        : [EmailTemplateRepo::defaultSubject($step['type']), EmailTemplateRepo::defaultBody($step['type'])];
                    (new EmailTemplatesController($app))->save($post([
                        'scope'                        => (string) $step['scope'],
                        'email_subject_' . $step['type'] => str_replace("\n", "\r\n", $wording[0]),
                        'email_body_' . $step['type']    => str_replace("\n", "\r\n", $wording[1]),
                        'email_enabled_' . $step['type'] => '1',
                    ]), []);
                    $pdo->upsertKey = null;
                    break;

                case 'composer_page':
                    // An email composer as the admin opens it, read back as its HTML. "page"
                    // names it; "id" is its address's id, a KIM entry by name or a number.
                    $composers = [
                        'member_email'          => [MemberController::class, 'emailMemberForm'],
                        'member_email_selected' => [MemberController::class, 'emailSelectedForm'],
                        'kim_email_member'      => [KimAdminController::class, 'emailMemberForm'],
                        'adoption_email'        => [AdoptionAdminController::class, 'emailForm'],
                    ];
                    [$composerClass, $composerMethod] = $composers[(string) $step['page']];
                    $opened  = new Request((array) ($step['query'] ?? []), [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
                    $reads[] = (new $composerClass($app))->{$composerMethod}($opened, ['id' => (string) ($ids[$step['id']] ?? $step['id'])])->getBody();
                    break;
                case 'emails_page':
                    // The Emails page as the admin opens it, read back as its HTML. "query" is
                    // its address's query, such as ['tab' => 'templates', 'listing' => 'global'].
                    $opened  = new Request((array) ($step['query'] ?? []), [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
                    $reads[] = (new \Luster\Controllers\Admin\EmailsController($app))->index($opened, [])->getBody();
                    break;
                case 'kim_email_member':
                    (new KimAdminController($app))->emailMember($post(['subject_suffix' => (string) $step['subject'], 'body' => (string) $step['body']]), ['id' => (string) $ids[$step['entry']]]);
                    break;
                case 'adoption_email':
                    (new AdoptionAdminController($app))->emailSend($post(['_csrf' => $app->getCSRF()->token(), 'subject' => (string) $step['subject'], 'body' => (string) $step['body']]), ['id' => (string) $step['id']]);
                    break;

                case 'kim_admin_edit':
                    (new KimAdminController($app))->edit($post($body + ['name' => 'A Fan', 'url' => '', 'fanlisting_id' => (string) $listing]), ['id' => (string) $ids[$step['entry']]]);
                    break;
                case 'kim_signup':
                    (new KimSignupController($app))->submit($post($body + ReadyForm::fields($app->getDatabase(), 'kim_signup', 0) + ['name' => 'Signed Up', 'email' => $email, 'url' => '', 'fanlisting_id' => (string) $listing, 'captcha_answer' => '7']), []);
                    $ids[(string) ($step['as'] ?? 'signed_up')] = $maxId('lstr_kim_members');
                    break;
                case 'kim_approve_all':
                    (new KimMemberRepo($app->getDatabase()))->approveByIds(array_values($ids));
                    break;
                default:
                    throw new RuntimeException('Unknown step ' . $step['do']);
            }
        } catch (\Throwable $e) {
            $error = $step['do'] . ': ' . get_class($e) . ': ' . $e->getMessage();
        }

        // A simulated failure is for the step after it, and only that one.
        if (!in_array($step['do'], ['fail_on', 'fail_on_after', 'fail_after'], true)) {
            $pdo->failOn   = null;
            $pdo->failWhen = null;
        }

        $flashes = [];
        $old     = [];
        foreach ($_SESSION as $key => $value) {
            if (str_starts_with((string) $key, 'lstr_flash_')) {
                if (str_contains((string) $key, 'old')) {
                    $old[(string) $key] = $value;
                } else {
                    $flashes[(string) $key] = $value;
                }
                // Kept when the next step is the page a browser would be redirected to.
                if (empty($step['keep_flashes'])) {
                    unset($_SESSION[$key]);
                }
            }
        }
        $stepFlashes[]    = $flashes;
        $stepOldFlashes[] = $old;
    }

    $results[] = $finish(false);
}

echo json_encode($results, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
