<?php

declare(strict_types=1);

/*
 Runs the real forms that read and save a member's extra-field answers against a
 fresh in-memory SQLite database for each scenario in a JSON file, and prints what
 happened as JSON. MemberFieldColumnsTest runs this in a child PHP process so
 mail() can be pointed at capture-mail.php through -d sendmail_path, which can't
 be changed at runtime, and error_log() at a file through -d error_log.

 Usage: php -d sendmail_path="<php> capture-mail.php <mail file>" -d error_log=<log file>
            member-save-harness.php <scenarios.json> <mail file> <log file>

 A scenario: {"layout": "owned"|"enth", "action": "...", "definitions": [...],
   "stored_raw": "the listing's field column as it's stored, instead of definitions",
   "extra_columns": ["fave", ...], "member": {"fave": "value", ...} (null for no member),
   "post": {...}, "queue_updates": bool, "fail_on": "regex", "seed_sql": ["..."],
   "lock_refused": ["address"], "before": {"match": "regex", "sql": "..."},
   "column_types": {"email": "VARCHAR(64)"}, "timezone": "the setting", "php_zone": "php.ini's",
   "render": "join"|"update" (then draw the real embed), "read_definitions": bool}

 Actions: join, add, edit, edit_get, update, roundtrip_edit, roundtrip_update,
 update_and_approve, display, queue_page, queue_overview, fields_page, none,
 field_edit_get, field_edit, field_add.
*/

use Luster\Controllers\Admin\FieldController;
use Luster\Controllers\Admin\MemberController;
use Luster\Controllers\Admin\PendingUpdateController;
use Luster\Controllers\Public\JoinController;
use Luster\Controllers\Public\UpdateController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Models\AdditionalField;
use Luster\Models\Member;
use Luster\Repositories\FieldRepo;
use Luster\Support\MembersTemplateRenderer;
use Luster\Tests\Unit\Support\ReadyForm;
use Luster\Tests\Unit\Support\TracingPdo;

$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';

[, $scenarioFile, $mailFile, $logFile] = $argv + [null, '', '', ''];
if (!is_file((string) $scenarioFile) || $mailFile === '' || $logFile === '') {
    fwrite(STDERR, "usage: member-save-harness.php <scenarios.json> <mail file> <log file>\n");
    exit(2);
}

// Never risk real mail: refuse to run unless mail() goes to the capture script.
if (!str_contains((string) ini_get('sendmail_path'), 'capture-mail.php')) {
    fwrite(STDERR, "member-save-harness.php: sendmail_path must point at capture-mail.php\n");
    exit(3);
}

if (!defined('LUSTER_BASE')) {
    define('LUSTER_BASE', $root);
}

const EXISTING_PASSWORD = 'existing-password-1';

/** @return array{0: Application, 1: TracingPdo, 2: string} */
function memberSaveFixture(string $root, array $s, string $passwordHash): array
{
    $isOwned = $s['layout'] === 'owned';

    $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_member_save_harness_' . uniqid('', true) . '.php';
    file_put_contents($cfgPath, '<?php return ' . var_export([
        'enth_table_prefix' => $isOwned ? '' : 'enth_',
        'app_url'           => 'https://luster.test',
        'site_url'          => 'https://fans.test',
        'site_name'         => 'Test Collective',
        'owner_name'        => 'Owner',
        'owner_email'       => 'owner@example.com',
    ] + (isset($s['timezone']) ? ['timezone' => $s['timezone']] : []), true) . ';');
    $app = new Application($root, $cfgPath);
    unlink($cfgPath);

    $pdo = TracingPdo::memory();
    $pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
    $pdo->sqliteCreateFunction('CURDATE', static fn(): string => date('Y-m-d'));
    $prop = new ReflectionProperty(Database::class, 'pdo');
    $prop->setAccessible(true);
    $prop->setValue($app->getDatabase(), $pdo);

    $definitions = $s['definitions'] ?? [];
    foreach ($definitions as $i => $d) {
        $definitions[$i] += ['label' => ucfirst((string) $d['name']), 'type' => 'text', 'required' => 0, 'options' => ''];
    }
    $stored = $s['stored_raw'] ?? ($definitions !== [] ? serialize($definitions) : '');

    // column_types narrows a column, the way real member tables are narrower than the forms allow.
    $type = static fn(string $column): string => (string) ($s['column_types'][$column] ?? 'TEXT');
    $cEmail    = $type('email');
    $cName     = $type('name');
    $cCountry  = $type('country');
    $cUrl      = $type('url');
    $cPassword = $type('password');

    $extraCols = '';
    foreach ($s['extra_columns'] ?? [] as $column) {
        // Quoted: SQLite won't take a bare "123" as a column name.
        $extraCols .= ', "' . $column . '" ' . $type((string) $column) . " NOT NULL DEFAULT ''";
    }

    if ($isOwned) {
        $pdo->exec("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, opened TEXT NULL)");
        $pdo->prepare("INSERT INTO owned (listingid, title, url, subject, dbtable, additional) VALUES (1, 'Moon FL', 'https://fans.test/moon/', 'The Moon', 'fl_moon', ?)")
            ->execute([$stored]);
        $table = 'fl_moon';
        $pdo->exec("CREATE TABLE fl_moon (
            email {$cEmail} NOT NULL PRIMARY KEY, name {$cName} NOT NULL DEFAULT '', country {$cCountry} NOT NULL DEFAULT '',
            url {$cUrl} NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, password {$cPassword} NOT NULL DEFAULT '',
            showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1, added {$type('added')} NULL{$extraCols})");
    } else {
        $pdo->exec("CREATE TABLE enth_fanlistings (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '',
            additional_info TEXT NOT NULL DEFAULT '', category INTEGER NOT NULL DEFAULT 0,
            upcoming INTEGER NOT NULL DEFAULT 0, trouble INTEGER NOT NULL DEFAULT 0, opened TEXT NULL)");
        $pdo->prepare("INSERT INTO enth_fanlistings (id, name, url, subject, dbprefix, additional_info) VALUES (1, 'Moon FL', 'https://fans.test/moon/', 'The Moon', 'fl_moon_', ?)")
            ->execute([$stored]);
        $table = 'fl_moon_members';
        $pdo->exec("CREATE TABLE fl_moon_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT, email {$cEmail} NOT NULL DEFAULT '', name {$cName} NOT NULL DEFAULT '',
            country {$cCountry} NOT NULL DEFAULT '', url {$cUrl} NOT NULL DEFAULT '', approved INTEGER NOT NULL DEFAULT 1,
            password {$cPassword} NOT NULL DEFAULT '', showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1,
            added {$type('added')} NULL, updated {$type('updated')} NULL{$extraCols})");
    }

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
        success_template TEXT NULL)");
    $pdo->prepare("INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated, listing_type, queue_updates) VALUES (1, '2020-01-01', 'fanlisting', ?)")
        ->execute([!empty($s['queue_updates']) ? 1 : 0]);
    $pdo->exec("CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_rate_limits (
        id INTEGER PRIMARY KEY AUTOINCREMENT, identifier TEXT NOT NULL, action TEXT NOT NULL,
        attempts INTEGER NOT NULL DEFAULT 1, last_attempt TEXT NULL, blocked_until TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_blacklist (id INTEGER PRIMARY KEY AUTOINCREMENT, pattern TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', created_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_email_templates (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
        enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '')");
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
    $pdo->exec("CREATE TABLE lstr_collective_update_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL, email TEXT NOT NULL,
        expires_at TEXT NOT NULL, used_at TEXT NULL, created_at TEXT NULL)");
    $pdo->exec("CREATE TABLE lstr_pending_updates (
        id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, member_email TEXT NOT NULL,
        changes TEXT NOT NULL DEFAULT '', submitted_at TEXT NOT NULL DEFAULT '2026-01-01 00:00:00', review_state TEXT NULL)");

    if (array_key_exists('member', $s) ? $s['member'] !== null : true) {
        $status = $s['status'] ?? 'approved';
        $row    = [
            'email'    => 'ann@example.com',
            'name'     => 'Ann',
            'country'  => 'Canada',
            'url'      => 'https://ann.test/',
            'password' => $passwordHash,
            'added'    => '2020-01-01',
        ] + ($isOwned
            ? ['pending' => ['approved' => 0, 'pending' => 1, 'rejected' => 2][$status]]
            : ['approved' => $status === 'approved' ? 1 : 0]);
        foreach ($s['member'] ?? [] as $column => $value) {
            $row[(string) $column] = $value;
        }
        $pdo->prepare('INSERT INTO ' . $table . ' ("' . implode('", "', array_map('strval', array_keys($row))) . '") VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    }
    if (!empty($s['second_listing'])) {
        // The same address in another listing, under another name. Unprefixed layout only.
        $pdo->exec("INSERT INTO owned (listingid, title, url, subject, dbtable) VALUES (2, 'Sun FL', 'https://fans.test/sun/', 'The Sun', 'fl_sun')");
        $pdo->exec("CREATE TABLE fl_sun (
            email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, password TEXT NOT NULL DEFAULT '',
            showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1, added TEXT NULL)");
        $pdo->exec("INSERT INTO fl_sun (email, name, url) VALUES ('ann@example.com', 'Sun Ann', 'https://sun-ann.test/')");
        $pdo->prepare('INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES (2, ?, ?)')
            ->execute(['ann@example.com', json_encode(['country' => 'Peru'])]);
    }
    foreach ($s['queued'] ?? [] as $q) {
        $pdo->prepare('INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, submitted_at, review_state) VALUES (?, ?, ?, ?, ?)')
            ->execute([$q['listing'] ?? 1, $q['email'] ?? 'ann@example.com', $q['changes_raw'] ?? json_encode($q['changes']), $q['submitted_at'] ?? '2026-01-01 00:00:00', $q['review_state'] ?? null]);
    }
    foreach ($s['seed_sql'] ?? [] as $sql) {
        $pdo->exec($sql);
    }

    // Only what the controller does is traced, never the fixture.
    $pdo->statements = [];

    return [$app, $pdo, $table];
}

function fileFrom(string $path, int $offset): string
{
    clearstatcache(true, $path);
    if (!is_file($path) || filesize($path) <= $offset) {
        return '';
    }
    return (string) file_get_contents($path, false, null, $offset);
}

/**
 * What a browser would post from the first form matching $xpath: every named
 * control, as rendered. Unticked boxes send nothing, and name[] makes a list.
 *
 * @return array<string, mixed>
 */
function postedFrom(string $html, string $xpath): array
{
    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $query = new DOMXPath($doc);
    $form  = $query->query($xpath)->item(0);
    if (!$form instanceof DOMElement) {
        throw new RuntimeException('No form matches ' . $xpath);
    }

    $post = [];
    $add  = static function (string $name, string $value) use (&$post): void {
        if (str_ends_with($name, '[]')) {
            $post[substr($name, 0, -2)][] = $value;
        } else {
            $post[$name] = $value;
        }
    };
    foreach ($query->query('.//input | .//textarea | .//select', $form) as $control) {
        $name = $control->getAttribute('name');
        if ($name === '') {
            continue;
        }
        if ($control->nodeName === 'textarea') {
            $add($name, $control->textContent);
        } elseif ($control->nodeName === 'select') {
            $picked = '';
            foreach ($query->query('.//option', $control) as $i => $option) {
                if ($i === 0 || $option->hasAttribute('selected')) {
                    $picked = $option->getAttribute('value');
                }
            }
            $add($name, $picked);
        } elseif (in_array($control->getAttribute('type'), ['checkbox', 'radio'], true)) {
            if ($control->hasAttribute('checked')) {
                $add($name, $control->getAttribute('value'));
            }
        } else {
            $add($name, $control->getAttribute('value'));
        }
    }

    return $post;
}

/**
 * Runs the real public/embed/{join,update}.php as a site owner's page would, on this
 * fixture's database. An embed boots from the live config/app.php beside it, so these
 * are copies in a temp folder whose bootstrap.php hands back this fixture's Application.
 * The session has to really be running, because the embed starts one.
 */
function renderEmbed(Application $app, string $root, string $embed): string
{
    static $tree = null;
    if ($tree === null) {
        $tree = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_embed_' . uniqid('', true);
        mkdir($tree . '/public/embed', 0777, true);
        mkdir($tree . '/vendor');
        mkdir($tree . '/config');
        mkdir($tree . '/sessions');
        file_put_contents($tree . '/vendor/autoload.php', "<?php\n");
        file_put_contents($tree . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($tree . '/bootstrap.php', "<?php\nreturn \$GLOBALS['lusterHarnessApp'];\n");
        foreach (['join.php', 'update.php'] as $file) {
            copy($root . '/public/embed/' . $file, $tree . '/public/embed/' . $file);
        }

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

    $GLOBALS['lusterHarnessApp'] = $app;
    $_SERVER['REQUEST_METHOD']   = 'GET';
    $_SERVER['REQUEST_URI']      = '/' . $embed;

    return (static function (string $lusterHarnessFile): string {
        $luster_fanlisting_id = 1;
        $luster_return        = true;
        return (string) require $lusterHarnessFile;
    })($tree . '/public/embed/' . $embed . '.php');
}

/** The form an embed drew, as a browser would post it, or null if it didn't draw one. */
function formIn(string $html, string $embed): ?array
{
    try {
        return postedFrom($html, '//form[contains(@class, "fl-form-' . $embed . '")]');
    } catch (RuntimeException) {
        return null;
    }
}

function addPost(array $post): array
{
    return $post + ['listing_id' => '1', 'email' => 'new@example.com', 'name' => 'New Fan', 'url' => '', 'country' => 'Canada',
        'showurl' => '1', 'status' => 'approved', 'email_fan' => '0'];
}

function joinPost(array $post): array
{
    return $post + ['_luster_embed_form' => 'm1', 'name' => 'New Fan', 'email' => 'new@example.com', 'url' => '', 'country' => 'Canada',
        'captcha_answer' => '7', 'password' => '', 'password_confirm' => ''];
}

$startingZone = date_default_timezone_get();
$results      = [];
// A cheap hash: this one is only ever compared, and the default cost takes about a second.
$passwordHash = password_hash(EXISTING_PASSWORD, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
foreach (json_decode((string) file_get_contents($scenarioFile), true, 512, JSON_THROW_ON_ERROR) as $s) {
    clearstatcache();
    $mailStart = is_file($mailFile) ? filesize($mailFile) : 0;
    $logStart  = is_file($logFile) ? filesize($logFile) : 0;

    // php_zone stands for php.ini's zone on the page an embed is included from.
    date_default_timezone_set((string) ($s['php_zone'] ?? $startingZone));
    [$app, $pdo, $table] = memberSaveFixture($root, $s, $passwordHash);
    $_SESSION = [
        'lstr_admin_id' => 1, 'lstr_admin_username' => 'admin',
        'lstr_update_authed_1' => 'ann@example.com', 'lstr_update_authed_stamp_1' => \Luster\Support\MemberSignIn::stamp($passwordHash),
    ];

    $get  = static fn(array $query): Request => new Request($query, [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
    $post = static fn(array $body): Request => new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);

    $rawRow = static fn(string $email = 'ann@example.com'): array|false => (static function () use ($pdo, $table, $email): array|false {
        $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE email = ?");
        $stmt->execute([$email]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    })();

    $rowBefore = $rawRow();
    if (isset($s['fail_on'])) {
        $pdo->failOn = $s['fail_on'];
        $pdo->failTimes = $s['fail_times'] ?? null;
    }
    foreach ($s['lock_refused'] ?? [] as $address) {
        $pdo->lockAnswers[$app->getMemberAddressLock()->nameFor(1, (string) $address)] = 0;
    }
    if (isset($s['before'])) {
        // Something happens once, at an exact point in what the controller does.
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $s): void {
            static $done = false;
            if (!$done && preg_match($s['before']['match'], $sql) === 1) {
                $done = true;
                $pdo->quiet($s['before']['sql']);
            }
        };
    }

    $error    = null;
    $response = null;
    $posted   = null;
    $display  = [];
    try {
        $members = new MemberController($app);
        switch ($s['action']) {
            case 'join':
                // The form as shown form_age seconds ago (a minute), and fill_trap fills the site's trap.
                $joinBody = ($s['post'] ?? []) + ReadyForm::fields($app->getDatabase(), 'join', 1, 7, (int) ($s['form_age'] ?? 60));
                if (!empty($s['fill_trap'])) {
                    $joinBody[(new \Luster\Support\FormGuard($app->getDatabase()))->trapName()] = 'https://spam.test/';
                }
                $response = (new JoinController($app))->submit($post(joinPost($joinBody)), ['id' => '1']);
                break;
            case 'add':
                $response = $members->add($post(addPost($s['post'] ?? [])), []);
                break;
            case 'edit':
                $response = $members->edit($post(($s['post'] ?? []) + ['member_email' => 'ann@example.com', 'email' => 'ann@example.com', 'name' => 'Ann', 'country' => 'Canada', 'url' => 'https://ann.test/', 'showurl' => '1']), ['id' => '1']);
                break;
            case 'edit_get':
                $response = $members->edit($get(['email' => 'ann@example.com']), ['id' => '1']);
                break;
            case 'update':
                $response = (new UpdateController($app))->submit($post(($s['post'] ?? []) + ['_luster_embed_form' => 'm1']), ['id' => '1']);
                break;
            case 'roundtrip_edit':
                $page     = $members->edit($get(['email' => 'ann@example.com']), ['id' => '1']);
                $posted   = postedFrom($page->getBody(), '//form[.//input[@name="member_email"] and .//input[@name="email"]]');
                $response = $members->edit($post($posted), ['id' => '1']);
                break;
            case 'roundtrip_update':
                $posted   = formIn(renderEmbed($app, $root, 'update'), 'update') ?? throw new RuntimeException('The update embed drew no form.');
                $response = (new UpdateController($app))->submit($post($posted), ['id' => '1']);
                break;
            case 'none':
                // Nothing happens first: only the form is drawn.
                break;
            case 'field_edit_get':
                $response = (new FieldController($app))->edit($get([]), ['fid' => '1', 'name' => $s['field']]);
                break;
            case 'field_edit':
                $response = (new FieldController($app))->edit($post($s['post'] ?? []), ['fid' => '1', 'name' => $s['field']]);
                break;
            case 'field_add':
                $response = (new FieldController($app))->add($post($s['post'] ?? []), ['fid' => '1']);
                break;
            case 'update_and_approve':
                $response = (new UpdateController($app))->submit($post(($s['post'] ?? []) + ['_luster_embed_form' => 'm1']), ['id' => '1']);
                foreach ($pdo->query('SELECT id FROM lstr_pending_updates')->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $display['queued_before_approval'][] = json_decode((string) $pdo->query('SELECT changes FROM lstr_pending_updates WHERE id = ' . (int) $id)->fetchColumn(), true);
                    (new PendingUpdateController($app))->approve($post([]), ['id' => (string) $id]);
                }
                break;
            case 'display':
                $fields = (new FieldRepo($app->getDatabase(), $app->getConfig()))->getFieldsForListing(1);
                $member = Member::fromRow($rowBefore);
                $tokens = '';
                foreach ($fields as $field) {
                    // The field's own token: {fan_field:name} for a field called name.
                    $tokens .= '[' . $field->name . '=' . $field->memberToken() . ']';
                }
                $display['token_row'] = MembersTemplateRenderer::render('{each_member}' . $tokens . '{/each_member}', [$member], $fields, '', 1);
                $display['block']     = MembersTemplateRenderer::render('{each_member}{fan_additional_fields}{/each_member}', [$member], $fields, '', 1);
                $display['cells']     = MembersTemplateRenderer::render('{each_member}{fan_additional_field_cells}{/each_member}', [$member], $fields, '', 1);
                $conditions = '{if_fan_additional_fields}ANY{/if_fan_additional_fields}{if_no_fan_additional_fields}NONE{/if_no_fan_additional_fields}';
                foreach ($fields as $field) {
                    $conditions .= '{if_fan_' . $field->name . '}HAS{/if_fan_' . $field->name . '}{if_no_fan_' . $field->name . '}LACKS{/if_no_fan_' . $field->name . '}';
                }
                $display['conditions'] = MembersTemplateRenderer::render('{each_member}' . $conditions . '{/each_member}', [$member], $fields, '', 1);
                $display['default']   = $app->getView()->renderFragment('members.php', [
                    'members_html' => null, 'pagination' => '', 'show_search' => false, 'sort' => 'name', 'country' => '', 'members_base' => '#',
                    'stats_line' => '', 'country_summary' => [], 'members' => [$member], 'fields' => $fields, 'join_url' => '#', 'date_format' => '',
                ]);
                $display['admin'] = $members->overview($get(['listing_id' => '1', 'status' => 'all']), [])->getBody();
                $display['csv']   = $members->export($get([]), ['id' => '1'])->getBody();
                break;
            case 'queue_page':
                $response = $members->overview($get(['listing_id' => '1', 'status' => 'pending']), []);
                break;
            case 'queue_overview':
                $response = $members->overview($get(['status' => 'pending']), []);
                break;
            case 'fields_page':
                $response = (new FieldController($app))->index($get([]), ['fid' => '1']);
                break;
            case 'embed_previews':
                // Run through embed-preview-harness.php, so the admin pages below run copies
                // of the real embeds on this fixture. First a fan opens the real Join form
                // in another tab: its entry and question are in the session. Then their
                // send was turned away, so a message and what they typed wait for them,
                // with where to send them back; another form's success waits too, and
                // they're signed in to Update.
                renderEmbed($app, $root, 'join');
                $_SESSION['lstr_flash_error:join:1']           = 'Incorrect answer, please try again.';
                $_SESSION['lstr_flash_old:join:1']             = ['name' => 'Waiting Fan', 'email' => 'waiting@example.com'];
                $_SESSION['lstr_flash_success_html:contact:1'] = '<p>Waiting success</p>';
                $_SESSION['lstr_embed_return_to']              = 'https://fans.test/join-page';
                $_SESSION['lstr_update_authed_1']              = 'ann@example.com';
                $csrf = $app->getCSRF()->token();
                $display['csrf'] = $csrf;
                $sessionBefore = $_SESSION;
                $GLOBALS['lusterHarnessApp'] = $app;
                // preview_fail_on makes the previews' embeds throw, not the fan's form.
                $pdo->failOn = $s['preview_fail_on'] ?? null;
                $codes = new \Luster\Controllers\Admin\EmbedCodesController($app);
                // Each as the real request is: the globals say what the Request does.
                $asRequest = static function (string $method, array $body): void {
                    $_SERVER['REQUEST_METHOD'] = $method;
                    $_POST = $body;
                };
                foreach ((array) ($s['previews'] ?? []) as $key) {
                    $asRequest('GET', []);
                    $display['preview:' . $key] = $codes->preview($get(['key' => $key, 'lid' => '1']), [])->getBody();
                }
                foreach ((array) ($s['compat'] ?? []) as $type) {
                    $body = ['_csrf' => $csrf, 'listing_id' => '1', 'embed_type' => $type];
                    $asRequest('POST', $body);
                    $_GET = ['from' => 'admin'];
                    $display['compat:' . $type] = $codes->compatTest($post($body), [])->getBody();
                    // The embed ran as a GET visit; the Compat Test's own request is back.
                    $display['compat_request:' . $type] = ['method' => $_SERVER['REQUEST_METHOD'] ?? null, 'get' => $_GET, 'post' => $_POST];
                    $_GET = [];
                }
                // The template editors' previews, which draw the forms themselves.
                foreach ((array) ($s['template_previews'] ?? []) as $type) {
                    $body = ['_csrf' => $csrf, 'template_type' => $type, 'template_html' => '{field_name}{captcha_block}{submit_button}'];
                    $asRequest('POST', $body);
                    $display['template:' . $type] = str_starts_with($type, 'collective_') || str_starts_with($type, 'kim_')
                        ? (new \Luster\Controllers\Admin\SettingsController($app))->previewCollectiveTemplate($post($body), [])->getBody()
                        : (new \Luster\Controllers\Admin\ListingController($app))->globalTemplatesPreview($post($body), [])->getBody();
                }
                $asRequest('GET', []);
                ksort($sessionBefore);
                $sessionAfter = $_SESSION;
                ksort($sessionAfter);
                $display['session_before']   = $sessionBefore;
                $display['session_after']    = $sessionAfter;
                $display['forms_before']     = $sessionBefore[\Luster\Support\FormGuard::SESSION_KEY] ?? [];
                $display['previewing_after'] = \Luster\Support\FormGuard::previewing();
                break;
            case 'template_previews':
                // The template editors' Previews of each [type, template] in $s['templates']: a
                // listing's through listing 1's Templates tab when "listing" is set, else through
                // Global Templates; the collective's (collective_ and kim_ types) through
                // Collective Templates. Each body is the Preview's whole page.
                renderEmbed($app, $root, 'join'); // starts the session
                $csrf = $app->getCSRF()->token();
                foreach ((array) ($s['templates'] ?? []) as $i => [$type, $html]) {
                    $body = ['_csrf' => $csrf, 'template_type' => $type, 'template_html' => $html];
                    $_SERVER['REQUEST_METHOD'] = 'POST';
                    $_POST = $body;
                    $display['template:' . $i] = match (true) {
                        str_starts_with($type, 'collective_') || str_starts_with($type, 'kim_')
                            => (new \Luster\Controllers\Admin\SettingsController($app))->previewCollectiveTemplate($post($body), [])->getBody(),
                        !empty($s['listing'])
                            => (new \Luster\Controllers\Admin\ListingController($app))->templatesPreview($post($body), ['id' => '1'])->getBody(),
                        default
                            => (new \Luster\Controllers\Admin\ListingController($app))->globalTemplatesPreview($post($body), [])->getBody(),
                    };
                }
                $_SERVER['REQUEST_METHOD'] = 'GET';
                $_POST = [];
                break;
            case 'embed_entries':
                // Also through embed-preview-harness.php: each [embed, listing] in $s['embeds']
                // is drawn for real, and the entry its form opened is recorded.
                renderEmbed($app, $root, 'join'); // starts the session
                $GLOBALS['lusterHarnessApp'] = $app;
                foreach ((array) ($s['embeds'] ?? []) as [$file, $lid]) {
                    $_SESSION[\Luster\Support\FormGuard::SESSION_KEY] = [];
                    $_SERVER['REQUEST_METHOD'] = 'GET';
                    $_SERVER['REQUEST_URI']    = '/' . $file;
                    $html = (static function (string $lusterHarnessFile, int $lusterHarnessLid): string {
                        $luster_fanlisting_id = $lusterHarnessLid;
                        $luster_return        = true;
                        return (string) require $lusterHarnessFile;
                    })(LUSTER_BASE . '/public/embed/' . $file . '.php', (int) $lid);
                    $opened = array_values($_SESSION[\Luster\Support\FormGuard::SESSION_KEY] ?? []);
                    $ids    = array_keys($_SESSION[\Luster\Support\FormGuard::SESSION_KEY] ?? []);
                    $display['entry:' . $file . ':' . $lid] = $opened === [] ? strip_tags(substr($html, 0, 300)) : [
                        'form'     => $opened[0]['form'],
                        'scope'    => $opened[0]['scope'],
                        'answered' => is_array($opened[0]['answer'] ?? null) && $opened[0]['answer'] !== [],
                        'in_page'  => str_contains($html, 'name="' . \Luster\Support\FormGuard::ID_FIELD . '" value="' . $ids[0] . '"'),
                        'opened'   => count($opened),
                    ];
                }
                break;
            default:
                throw new RuntimeException('Unknown action ' . $s['action']);
        }
    } catch (\Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
    }

    // Simulated failures were for the controller; reading the results mustn't hit them.
    $pdo->failOn         = null;
    $pdo->beforeStatement = null;
    $pdo->lockAnswers    = [];

    $queue = [];
    foreach ($pdo->query('SELECT member_email, changes FROM lstr_pending_updates')->fetchAll(PDO::FETCH_ASSOC) as $q) {
        $queue[] = ['email' => $q['member_email'], 'changes' => json_decode((string) $q['changes'], true)];
    }

    // Before the form is drawn, because drawing it uses them up.
    $flashes = [];
    foreach ($_SESSION as $key => $value) {
        if (str_starts_with((string) $key, 'lstr_flash_')) {
            $flashes[(string) $key] = $value;
        }
    }
    $statements = $pdo->statements;

    $rendered = null;
    $form     = null;
    if (isset($s['render'])) {
        try {
            $rendered = renderEmbed($app, $root, $s['render']);
            $form     = formIn($rendered, $s['render']);
        } catch (\Throwable $e) {
            $error ??= 'Drawing the form: ' . get_class($e) . ': ' . $e->getMessage();
        }
    }

    $storedFields = [];
    if (!empty($s['read_definitions'])) {
        foreach ((new FieldRepo($app->getDatabase(), $app->getConfig()))->getFieldsForListing(1) as $field) {
            $storedFields[$field->name] = ['type' => $field->type, 'options' => $field->options, 'required' => $field->required, 'label' => $field->label, 'type_label' => $field->typeLabel(), 'kind' => $field->controlKind()];
        }
    }

    $results[] = [
        'php_zone_after' => date_default_timezone_get(),
        'rendered'   => $rendered,
        'form'       => $form,
        'fields'     => $storedFields,
        'error'      => $error,
        'status'     => $response?->getStatus(),
        'redirect'   => $response?->isRedirect() ? $response->getRedirectUrl() : null,
        'body'       => $response instanceof Response && !$response->isRedirect() ? $response->getBody() : '',
        'flashes'    => $flashes,
        'before'     => $rowBefore,
        'row'        => $rawRow(),
        'new_row'    => $rawRow('new@example.com'),
        'row_count'  => (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(),
        'queue'      => $queue,
        'posted'     => $posted,
        'display'    => $display,
        'statements' => $statements,
        'mail'       => fileFrom($mailFile, $mailStart),
        'log'        => fileFrom($logFile, $logStart),
    ];
}

echo json_encode($results, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
