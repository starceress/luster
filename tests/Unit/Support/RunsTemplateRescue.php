<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\TemplateRescueGroups;

/**
 * Drives the Fanatically template import in-process: the app with the tables the
 * import reads and writes (in SQLite, through TracingPdo, so a test can see every
 * statement), a fake LUSTER_BASE for the saved preview, and the steps as the admin
 * page takes them (upload, preview, folder matches, the import form).
 *
 * A test using it runs in a separate process (makeController() defines
 * LUSTER_BASE), and tearDown() removes the fake base folder.
 */
trait RunsTemplateRescue
{
    private string $base = '';
    private TracingPdo $pdo;
    private Application $app;

    /** Builds the app, the tables the import reads and writes, and the fake base dir. */
    private function makeController(): ImportController
    {
        $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_tpl_apply_test_' . uniqid('', true);
        mkdir($this->base . '/storage/cache', 0777, true);
        // admin/layout.php stamps these with filemtime() for cache-busting.
        mkdir($this->base . '/public/assets/css', 0777, true);
        mkdir($this->base . '/public/assets/js', 0777, true);
        foreach (['theme-init.js', 'filter-panel-init.js', 'admin.js'] as $script) {
            touch($this->base . '/public/assets/js/' . $script);
        }
        define('LUSTER_BASE', $this->base);
        // What Luster notes in the error log goes to a file, not the test's output.
        ini_set('error_log', $this->base . '/error.log');

        $cfgPath = $this->base . '/app.php';
        file_put_contents($cfgPath, '<?php return ' . var_export(['app_url' => 'https://luster.test'], true) . ';');
        // Real repo root, so the admin views render; the preview cache lives under LUSTER_BASE.
        $this->app = new Application(dirname(__DIR__, 3), $cfgPath);

        // TracingPdo records every statement, so the tests can prove what's never
        // touched. The tables have the unique keys the real ones do, so a plain
        // INSERT into a row that's already there fails the same way.
        $this->pdo = TracingPdo::memory();
        $this->pdo->exec("CREATE TABLE lstr_email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '',
            UNIQUE (fanlisting_id, type))");
        $this->pdo->exec("CREATE TABLE lstr_email_template_revisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            had_row INTEGER NOT NULL DEFAULT 1, enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '',
            body TEXT NOT NULL DEFAULT '', left_fingerprint TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->exec("CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '',
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL)");
        $this->pdo->exec("CREATE TABLE lstr_template_revisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, template_key TEXT NOT NULL,
            value TEXT NULL, saved_by_admin_id INTEGER NOT NULL DEFAULT 0, saved_at TEXT NULL)");
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $this->pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('template_check_revision', '0')");
        $this->pdo->exec('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, stats_template TEXT NULL,
            join_form_template TEXT NULL, update_form_template TEXT NULL, reset_form_template TEXT NULL,
            affiliates_section_template TEXT NULL, codes_template TEXT NULL, success_template TEXT NULL, last_updated TEXT NULL)');

        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->app->getDatabase(), $this->pdo);

        return new ImportController($this->app);
    }

    protected function tearDown(): void
    {
        if ($this->base === '' || !is_dir($this->base)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->base);
    }

    /**
     * Uploads a ZIP through the real upload step.
     *
     * @param array<string, string> $files
     */
    private function upload(ImportController $controller, array $files): Response
    {
        $zipPath = $this->base . '/upload.zip';
        $zip     = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $this->uploadZip($controller, $zipPath);
    }

    private function uploadZip(ImportController $controller, string $zipPath): Response
    {
        $_SESSION = ['lstr_admin_id' => 1];
        $file     = ['name' => 'site.zip', 'type' => 'application/zip', 'tmp_name' => $zipPath, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($zipPath)];

        return $controller->templateImport(new Request([], [], ['REQUEST_METHOD' => 'POST'], ['template_zip' => $file], []), []);
    }

    /**
     * A download as the preview's links send it: naming the session's upload
     * (?upload=), unless the query names one itself.
     *
     * @param array<string, string> $query
     */
    private function downloadRequest(array $query): Request
    {
        return new Request($query + ['upload' => (string) ($_SESSION['lstr_tpl_rescue_handle'] ?? '')], [], ['REQUEST_METHOD' => 'GET'], [], []);
    }

    private function previewPage(ImportController $controller): string
    {
        return $controller->templatePreview(new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []), [])->getBody();
    }

    /** @return array<string, mixed> the saved preview's rows file */
    private function meta(): array
    {
        $path = $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.json';
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** A row's number, found by its path. */
    private function rowOf(string $path): int
    {
        foreach ($this->meta()['rows'] as $row) {
            if ($row['source_path'] === $path) {
                return (int) $row['id'];
            }
        }
        self::fail('No preview row for ' . $path);
    }

    private function addListing(string $subject, string $url): int
    {
        $this->pdo->prepare('INSERT INTO owned (title, subject, url) VALUES (:t, :s, :u)')->execute(['t' => $subject, 's' => $subject, 'u' => $url]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Saves folder matches the way the preview's folder form posts them.
     *
     * @param array<string, int> $matches folder => listing id (0 = don't import)
     */
    private function matchFolders(ImportController $controller, array $matches): Response
    {
        return $this->postFolders($controller, $this->folderForm($this->previewPage($controller), $matches));
    }

    /**
     * The folder form as a preview page fills it: a menu choice for each of its
     * folders, and what the page was drawn from (scope).
     *
     * @param array<string, int> $matches folder => listing id (0 = don't import)
     * @return array{listing: array<string, string>, scope: string}
     */
    private function folderForm(string $page, array $matches): array
    {
        preg_match_all('~<code class="mono-sm">([^<]*)</code></td>\s*<td>\s*<div class="select-wrap">\s*<select name="listing\[(\d+)\]"~', $page, $menus, PREG_SET_ORDER);
        $post = ['listing' => [], 'scope' => $this->scopeOf($page)];
        foreach ($menus as [, $folder, $index]) {
            $post['listing'][$index] = (string) ($matches[html_entity_decode($folder, ENT_QUOTES)] ?? 0);
        }

        return $post;
    }

    /** @param array<string, mixed> $post */
    private function postFolders(ImportController $controller, array $post): Response
    {
        return $controller->templateFolders(new Request([], $post, ['REQUEST_METHOD' => 'POST'], [], []), []);
    }

    /**
     * The apply form as the preview page fills it, with the given rows ticked
     * everywhere they're offered (a site-wide affiliates or codes page can be offered
     * for its Global Template and for the collective page).
     *
     * @param list<int> $rows
     * @return array{pick: array<string, string>, expect: array<string, string>, scope: string}
     */
    private function formFor(ImportController $controller, array $rows): array
    {
        $page = $this->previewPage($controller);
        preg_match_all('~name="pick\[([^\]"]+)\]" value="(\d+)"~', $page, $picks, PREG_SET_ORDER);
        preg_match_all('~name="expect\[([^\]"]+)\]" value="([0-9a-f]{64})"~', $page, $expects, PREG_SET_ORDER);

        $form = ['pick' => [], 'expect' => [], 'scope' => $this->scopeOf($page)];
        foreach ($picks as [, $dest, $row]) {
            if (in_array((int) $row, $rows, true)) {
                $form['pick'][$dest] = $row;
            }
        }
        $ticked = array_map('intval', array_unique(array_values($form['pick'])));
        sort($ticked);
        $asked = array_values(array_unique($rows));
        sort($asked);
        self::assertSame($asked, $ticked, 'Every row asked for can be ticked on the page');
        foreach ($expects as [, $dest, $fingerprint]) {
            $form['expect'][$dest] = $fingerprint;
        }

        return $form;
    }

    /**
     * The apply form with exactly these destinations ticked, each for the one row
     * the page offers there: the way to take a file's Global Template without its
     * collective page, or the other way round.
     *
     * @param list<string> $destinations destination ids ("site:listing_default_codes_template", ...)
     * @return array{pick: array<string, string>, expect: array<string, string>, scope: string}
     */
    private function formForDestinations(ImportController $controller, array $destinations): array
    {
        $page = $this->previewPage($controller);
        preg_match_all('~name="pick\[([^\]"]+)\]" value="(\d+)"~', $page, $picks, PREG_SET_ORDER);
        preg_match_all('~name="expect\[([^\]"]+)\]" value="([0-9a-f]{64})"~', $page, $expects, PREG_SET_ORDER);

        $form = ['pick' => [], 'expect' => [], 'scope' => $this->scopeOf($page)];
        foreach ($picks as [, $dest, $row]) {
            if (in_array($dest, $destinations, true)) {
                $form['pick'][$dest] = $row;
            }
        }
        $ticked = array_keys($form['pick']);
        sort($ticked);
        sort($destinations);
        self::assertSame($destinations, $ticked, 'Every destination asked for can be ticked on the page');
        foreach ($expects as [, $dest, $fingerprint]) {
            $form['expect'][$dest] = $fingerprint;
        }

        return $form;
    }

    /**
     * What a preview page's forms were drawn from (its upload and folder matches).
     * The folder form and the import form carry the same one.
     */
    private function scopeOf(string $page): string
    {
        self::assertSame(1, preg_match('~name="scope" value="([0-9a-f]{64})"~', $page, $m), 'The page\'s forms say what they were drawn from');
        preg_match_all('~name="scope" value="([0-9a-f]{64})"~', $page, $all);
        self::assertCount(1, array_unique($all[1]), 'Both forms on a page were drawn from the same thing');
        return $m[1];
    }

    /** @param array<string, mixed> $post */
    private function post(ImportController $controller, array $post): Response
    {
        $this->pdo->statements = [];
        return $controller->templateApply(new Request([], $post, ['REQUEST_METHOD' => 'POST'], [], []), []);
    }

    /** @param list<int> $rows */
    private function submit(ImportController $controller, array $rows): Response
    {
        return $this->post($controller, $this->formFor($controller, $rows));
    }

    /**
     * Statements the apply step ran against the email templates or revisions tables.
     *
     * @return list<string>
     */
    private function templateWrites(): array
    {
        return array_values(array_filter(
            $this->pdo->statements,
            static fn(string $sql): bool => str_contains($sql, 'lstr_email_templates') || str_contains($sql, 'lstr_template_revisions'),
        ));
    }

    private function setting(string $key): string|false|null
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :k');
        $stmt->execute(['k' => $key]);
        return $stmt->fetchColumn();
    }

    private function listingTemplate(int $listingId, string $column = 'stats_template'): string|false|null
    {
        $stmt = $this->pdo->prepare("SELECT {$column} FROM lstr_fanlisting_settings WHERE fanlisting_id = :id");
        $stmt->execute(['id' => $listingId]);
        return $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|false */
    private function email(int $listingId, string $type): array|false
    {
        $stmt = $this->pdo->prepare('SELECT enabled, subject, body FROM lstr_email_templates WHERE fanlisting_id = :f AND type = :t');
        $stmt->execute(['f' => $listingId, 't' => $type]);
        return $stmt->fetch();
    }

    private function assertNothingSaved(): void
    {
        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertFalse($this->pdo->inTransaction(), 'The transaction is never left open');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM lstr_site_settings WHERE setting_key <> 'template_check_revision'")->fetchColumn());
        self::assertSame('0', $this->pdo->query("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'template_check_revision'")->fetchColumn(), 'The revision stays where it was');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_fanlisting_settings')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_email_template_revisions')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_template_revisions')->fetchColumn());
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
    }

    /**
     * The apply form with every place the page offers ticked, each for the first
     * file offered there. Empty when the page offers nothing.
     *
     * @return array{pick: array<string, string>, expect: array<string, string>, scope: string}
     */
    private function formForEverything(ImportController $controller): array
    {
        $page = $this->previewPage($controller);
        preg_match_all('~name="pick\[([^\]"]+)\]" value="(\d+)"~', $page, $picks, PREG_SET_ORDER);
        preg_match_all('~name="expect\[([^\]"]+)\]" value="([0-9a-f]{64})"~', $page, $expects, PREG_SET_ORDER);

        $form = ['pick' => [], 'expect' => [], 'scope' => $picks === [] ? '' : $this->scopeOf($page)];
        foreach ($picks as [, $dest, $row]) {
            $form['pick'][$dest] ??= $row;
        }
        foreach ($expects as [, $dest, $fingerprint]) {
            $form['expect'][$dest] = $fingerprint;
        }

        return $form;
    }

    /** The report of an upload (the session's, unless another is named). */
    private function reportPage(ImportController $controller, ?string $handle = null): Response
    {
        $handle ??= (string) ($_SESSION['lstr_tpl_rescue_handle'] ?? '');

        return $controller->templateReport(new Request(['upload' => $handle], [], ['REQUEST_METHOD' => 'GET'], [], []), []);
    }

    /**
     * What's saved now at a place in Luster (null: nothing).
     *
     * @param array<string, mixed> $dest a destination: its type, key and scope
     */
    private function savedAt(array $dest): ?string
    {
        [$sql, $params] = match ($dest['type']) {
            'site'  => ['SELECT setting_value FROM lstr_site_settings WHERE setting_key = :k', ['k' => $dest['key']]],
            'email' => ['SELECT body FROM lstr_email_templates WHERE fanlisting_id = :s AND type = :k', ['s' => $dest['scope'], 'k' => $dest['key']]],
            default => ['SELECT ' . $dest['key'] . ' FROM lstr_fanlisting_settings WHERE fanlisting_id = :s', ['s' => $dest['scope']]],
        };
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * The upload's places in Luster, as its report draws them, each with what's saved
     * there now (null: nothing).
     *
     * @return array<string, ?string>
     */
    private function savedEverywhere(ImportController $controller): array
    {
        $saved = [];
        foreach ($this->reportDestinations($controller) as $id => $dest) {
            $saved[$id] = $this->savedAt($dest);
        }

        return $saved;
    }

    /** @return array<string, array<string, mixed>> */
    private function reportDestinations(ImportController $controller): array
    {
        $step = new \ReflectionMethod($controller, 'tplRescueReportDestinations');
        $step->setAccessible(true);

        return $step->invoke($controller, $this->meta(), []);
    }

    /**
     * The report of the upload just imported, checked against the database: each
     * place it says came over holds that part's text, exactly as the preview showed
     * it; those are the places the import saved; and every other place holds what it
     * did before ($before, from savedEverywhere()).
     *
     * @param array<string, ?string> $before
     * @return list<array<string, mixed>> the report's lines
     */
    private function assertTheReportIsWhatsSaved(ImportController $controller, array $before): array
    {
        $lines = $this->linesCoveringTheUpload($controller, true);
        $meta  = $this->meta();
        $rows  = [];
        foreach ($meta['rows'] as $row) {
            $rows[(int) $row['id']] = $row;
        }
        $dests = $this->reportDestinations($controller);
        $came  = [];
        foreach ($lines as $line) {
            if ($line['group'] !== TemplateRescueGroups::IMPORTED) {
                continue;
            }
            $part = TemplateRescueGroups::part($rows[(int) $line['row']], (string) $line['part']);
            self::assertSame((string) $part['translated_sha256'], hash('sha256', (string) $this->savedAt($dests[$line['dest']])), $line['dest'] . ' holds what came over');
            self::assertArrayNotHasKey($line['dest'], $came, 'One line came over at ' . $line['dest']);
            $came[$line['dest']] = true;
        }
        $said = array_keys($meta['imported']['saved']);
        $got  = array_keys($came);
        sort($said);
        sort($got);
        self::assertSame($said, $got, 'The places the report says came over are the ones the import saved');
        foreach ($dests as $id => $dest) {
            if (!isset($came[$id])) {
                self::assertSame($before[$id] ?? null, $this->savedAt($dest), $id . ' holds what it did before');
            }
        }

        return $lines;
    }

    /**
     * Each line's group for a readable file of the upload as it is now, part by part
     * ('group:part' for a part that isn't the file itself), on the preview or, with
     * $report, on the report after the import.
     *
     * @return list<string>
     */
    private function groupsOf(ImportController $controller, string $path, bool $report = false): array
    {
        $groups = [];
        foreach ($this->linesCoveringTheUpload($controller, $report) as $line) {
            if ($line['row'] !== null && $line['row'] === $this->rowOf($path)) {
                $groups[] = $line['group'] . ($line['part'] === null || $line['part'] === '' ? '' : ':' . $line['part']);
            }
        }

        return $groups;
    }

    /** One section of the preview page (or of the page given), from its heading to the next. */
    private function sectionOf(ImportController $controller, string $heading, ?string $page = null): string
    {
        $page = html_entity_decode($page ?? $this->previewPage($controller), ENT_QUOTES);
        $from = strpos($page, '<h2 class="section-heading">' . $heading);
        self::assertNotFalse($from, $heading);
        $rest = substr($page, $from + 1);
        $next = min(array_filter([strpos($rest, '<h2 class="section-heading">'), strpos($rest, '<details'), strlen($rest)], static fn($at): bool => $at !== false));

        return substr($rest, 0, $next);
    }

    /**
     * The preview's lines for the upload as it is now (or, with $report, its report's,
     * drawn with the import's record), checked to cover all of it: each part at each
     * place it can go (and each part with none) in exactly one line, every file named
     * by at least one.
     *
     * @return list<array<string, mixed>>
     */
    private function linesCoveringTheUpload(ImportController $controller, bool $report = false): array
    {
        $meta = $this->meta();
        $rows = [];
        foreach ($meta['rows'] as $row) {
            $rows[(int) $row['id']] = $row;
        }
        $call = static function (string $method, mixed ...$args) use ($controller): mixed {
            $step = new \ReflectionMethod($controller, $method);
            $step->setAccessible(true);
            return $step->invoke($controller, ...$args);
        };
        if ($report) {
            self::assertIsArray($meta['imported'] ?? null, 'The upload was imported');
            $destinations = $call('tplRescueReportDestinations', $meta, []);
            $lines        = TemplateRescueGroups::lines($rows, $meta['rejected'], $destinations, $meta['imported']);
        } else {
            [$folders]      = $call('tplRescueFolders', $meta['rows'], $meta['rejected']);
            $folderListings = $call('tplRescueFolderListings', $meta, $folders) ?? [];
            $destinations   = $call('tplRescueDestinations', $meta['rows'], $folderListings);
            $lines          = TemplateRescueGroups::lines($rows, $meta['rejected'], $destinations);
        }

        $want = [];
        $offered = [];
        foreach ($destinations as $id => $dest) {
            foreach ($dest['candidates'] as $rowId) {
                $offered[$rowId][TemplateRescueGroups::partFor($rows[$rowId], $dest['key'])][] = $id;
            }
        }
        foreach ($rows as $rowId => $row) {
            foreach (TemplateRescueGroups::partsOf($row) as $part) {
                foreach ($offered[$rowId][$part] ?? [''] as $dest) {
                    $want[] = $rowId . '|' . $part . '|' . $dest;
                }
            }
        }
        $got = [];
        foreach ($lines as $line) {
            if ($line['row'] !== null && $line['part'] !== null) {
                $got[] = $line['row'] . '|' . $line['part'] . '|' . ($line['dest'] ?? '');
            }
        }
        sort($want);
        sort($got);
        self::assertSame($want, $got, 'Each part at each place it can go, and each part with none, is in exactly one line');

        $named = [];
        foreach ($lines as $line) {
            foreach ($line['files'] as $file) {
                $named[$file] = true;
            }
        }
        foreach ($rows as $rowId => $row) {
            self::assertArrayHasKey('e' . $rowId, $named, $row['source_path'] . ' is named by a line');
        }
        foreach ($meta['rejected'] as $i => $entry) {
            self::assertArrayHasKey('r' . $i, $named, $entry['path'] . ' is named by a line');
        }

        return $lines;
    }
}
