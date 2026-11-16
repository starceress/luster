<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateRescueScope;
use Luster\Import\ZipTemplateReader;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Support\EmailTemplateChanges;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The template rescue's upload, preview, folder matching and apply steps.
 *
 * Each picked file goes to its own place in Luster (a listing's template, a
 * collective template, a global email), and the whole selection is saved together
 * or not at all. templateApply() must not trust a preview saved before an update
 * (Fanatically's lost-password email became manual-only), a destination changed
 * since the preview, or a listing deleted since. The upload reads whole-site ZIPs
 * file by file.
 *
 * Runs in a separate process because it defines the global LUSTER_BASE (the
 * preview cache lives under LUSTER_BASE/storage/cache).
 */
final class FanaticallyTemplateApplyTest extends TestCase
{
    private const HANDLE = '0123456789abcdef0123456789abcdef';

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
        $this->app = new Application(dirname(__DIR__, 2), $cfgPath);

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
        $this->pdo->exec('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, stats_template TEXT NULL,
            join_form_template TEXT NULL, update_form_template TEXT NULL, reset_form_template TEXT NULL,
            affiliates_section_template TEXT NULL, codes_template TEXT NULL, last_updated TEXT NULL)');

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
     * Writes a preview cache the way the upload does, with a stored translation
     * that may no longer match today's rules.
     *
     * @param array<string, mixed> $storedTranslation
     */
    private function writePreview(string $path, string $content, array $storedTranslation): void
    {
        // The preview stores a fingerprint of the translation, not its text.
        if (array_key_exists('translated_content', $storedTranslation)) {
            $storedTranslation['translated_sha256'] = hash('sha256', (string) $storedTranslation['translated_content']);
            unset($storedTranslation['translated_content']);
        }

        // Two files, as the upload saves them: the rows, and the file texts one per line.
        $entry = [
            'path'      => $path,
            'category'  => 'email',
            'kind'      => basename($path),
            'level'     => 'site',
            'folder'    => null,
            'known'     => true,
            'note'      => null,
            'content'   => $content,
            'sha256'    => hash('sha256', $content),
            'state'     => 'changed',
            'reference' => 'in_zip_default',
            'conflict'  => null,
        ];
        $payload = [
            'admin_id'   => 1,
            'created_at' => time(),
            'rejected'   => [],
            'rows'       => [array_merge([
                'id'                    => 0,
                'source_path'           => $path,
                'category'              => 'email',
                'kind'                  => basename($path),
                'level'                 => 'site',
                'folder'                => null,
                'state'                 => 'changed',
                'stock'                 => false,
                'unmapped_tokens'       => [],
                'unmapped_count'        => 0,
                'contains_php'          => false,
                'unsupported_structure' => false,
            ], $storedTranslation)],
        ];
        $cache = $this->base . '/storage/cache/tpl_rescue_' . self::HANDLE;
        file_put_contents($cache . '.json', json_encode($payload, JSON_THROW_ON_ERROR));
        file_put_contents($cache . '.entries', json_encode($entry, JSON_THROW_ON_ERROR) . "\n");

        $_SESSION = ['lstr_admin_id' => 1, 'lstr_tpl_rescue_handle' => self::HANDLE];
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
        $page = $this->previewPage($controller);
        preg_match_all('~<code class="mono-sm">([^<]*)</code></td>\s*<td>\s*<div class="select-wrap">\s*<select name="listing\[(\d+)\]"~', $page, $menus, PREG_SET_ORDER);
        $post = ['listing' => []];
        foreach ($menus as [, $folder, $index]) {
            $post['listing'][$index] = (string) ($matches[html_entity_decode($folder, ENT_QUOTES)] ?? 0);
        }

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

    /** What a preview page's import form was drawn from (its upload and folder matches). */
    private function scopeOf(string $page): string
    {
        self::assertSame(1, preg_match('~name="scope" value="([0-9a-f]{64})"~', $page, $m), 'The import form says what it was drawn from');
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
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_site_settings')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_fanlisting_settings')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_email_template_revisions')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_template_revisions')->fetchColumn());
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
    }

    // -------------------------------------------------------------------------
    // A preview from before an update
    // -------------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testPreviewFromBeforeTheUpdateCannotImportTheLostPasswordEmail(): void
    {
        $controller = $this->makeController();
        $path       = 'templates/email/lostpassword.txt';
        $source     = "Hi {name},\n\nYour password is: {password}\n\n{owner_name}";

        // What the old translator stored: importable, aimed at Luster's reset email.
        $this->writePreview($path, $source, [
            'translated_content'  => "Hi {fan_name},\n\nYour password is: {fan_password}\n\n{owner_name}",
            'target_template_key' => 'email:reset',
            'importable'          => true,
        ]);

        $response = $this->submit($controller, [0]);

        self::assertSame([], $this->templateWrites(), 'The reset email must not be read or written');
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);

        // Follow the redirect: the preview page has to tell the owner what to do.
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = $this->previewPage($controller);
        self::assertStringContainsString('so templates/email/lostpassword.txt would come out differently now', $page);
        self::assertStringContainsString('Upload the ZIP again', $page);
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, 'The message is shown once, then cleared');
    }

    /** @runInSeparateProcess */
    public function testPreviewWhoseTranslationNoLongerMatchesImportsNothing(): void
    {
        $controller = $this->makeController();
        $path       = 'templates/email/join.txt';

        // Still importable today, but the preview showed different output.
        $this->writePreview($path, 'Dear {name},', [
            'translated_content'  => 'Dear {name_from_an_older_mapping},',
            'target_template_key' => 'email:join',
            'importable'          => true,
        ]);

        $this->submit($controller, [0]);

        self::assertSame([], $this->templateWrites());
        self::assertStringContainsString('join.txt', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    // -------------------------------------------------------------------------
    // Reading the ZIP and the preview page
    // -------------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testAWholeSiteZipIsPreviewedFileByFileWithWhereEachOneSits(): void
    {
        $controller = $this->makeController();
        $files = [
            'site/fanatically/admin/default-templates/display/stats.php'  => '<p>{title}</p>',
            'site/fanatically/admin/default-templates/display/joined.php' => '<p>stock joined</p>',
            'site/fanatically/admin/default-templates/display/collective-affiliates.php' => '<p>stock collective</p>',
            'site/fanatically/admin/default-templates/style.css'          => '.fan-stats {}',
            'site/fanatically/templates/display/stats.php'                => '<p>Site: {title}</p>',
            'site/fanatically/templates/display/joined.php'               => '<p>stock joined</p>',
            'site/fanatically/templates/display/collective-affiliates.php' => '<p>stock collective</p>',
            'site/fanatically/templates/style.css'                        => '.fan-stats {}',
            'site/moon/templates/stats.php'                               => '<p>Moon: {title}</p>',
            'site/star/templates/stats.php'                               => '<p>Star: {title}</p>',
        ];
        // More files than the old 250-entry limit, as a whole-site ZIP has.
        for ($i = 0; $i < 300; $i++) {
            $files["site/images/pic{$i}.gif"] = 'GIF89a';
        }

        $response = $this->upload($controller, $files);

        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = $this->previewPage($controller);
        self::assertStringContainsString('site/fanatically', $page, 'Says where the Fanatically folder is');
        foreach (['site/fanatically/templates/display/stats.php', 'site/moon/templates/stats.php', 'site/star/templates/stats.php'] as $path) {
            self::assertStringContainsString('<code class="mono-sm">' . $path . '</code>', $page, $path . ' is shown by its full path');
        }
        self::assertStringContainsString('Listing folder: site/moon', $page);
        self::assertStringContainsString('Listing folder: site/star', $page);

        // The site-wide Stats can become the Global Template, and the two folders'
        // Stats go to their listings. All three wait for the folders to be matched:
        // the matches say which listings the Global Template won't reach.
        self::assertSame(0, substr_count($page, 'class="importable-cb"'));
        self::assertStringContainsString('<strong>Global Templates: Stats</strong>', $page);
        self::assertStringContainsString('Save the folder matches first: 2 of your fanlisting folders have their own Stats', $page);
        self::assertStringContainsString('<select name="listing[0]"', $page);
        self::assertStringContainsString('<select name="listing[1]"', $page);
        self::assertStringContainsString('Save the folder matches', $page);
        self::assertStringContainsString('Not matched to a listing', $page);

        // The untouched files are listed apart and never offered, a stock collective
        // version and stylesheet included (not sent to "copy by hand").
        self::assertStringContainsString('own defaults (3)', $page);
        self::assertStringContainsString('the default in your ZIP', $page);
        self::assertStringNotContainsString('collective versions yet', $page);
        self::assertStringNotContainsString('stylesheet styles its own class names', $page);
    }

    /** @runInSeparateProcess */
    public function testAnUntouchedDefaultCantBeImportedEvenIfPostedAnyway(): void
    {
        $controller = $this->makeController();
        $stock      = "Dear {name},\n\nWelcome to {title}!";
        $this->upload($controller, [
            'admin/default-templates/email/join.txt' => $stock,
            'templates/email/join.txt'               => $stock,
        ]);
        self::assertStringNotContainsString('class="importable-cb"', $this->previewPage($controller));

        // Row 0 is that join.txt, posted anyway, with what the global Join email holds.
        $this->post($controller, [
            'pick'   => ['email:0:join' => '0'],
            'expect' => ['email:0:join' => EmailTemplateChanges::fingerprint(null)],
        ]);

        self::assertSame([], $this->templateWrites());
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertStringContainsString('doesn\'t match the preview', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /**
     * Fanatically deletes untouched templates, so a templates folder can hold
     * nothing but the stylesheet. It's still offered for download.
     *
     * @runInSeparateProcess
     */
    public function testAStylesheetOnlyZipOffersTheStylesheet(): void
    {
        $controller = $this->makeController();
        $response   = $this->upload($controller, ['templates/style.css' => '.fan-stats { color: pink; }']);

        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = $this->previewPage($controller);
        self::assertStringContainsString('download?id=0', $page);
        self::assertStringContainsString('stylesheet styles its own class names', $page);

        // The download is the stylesheet itself.
        ob_start();
        $controller->templateDownload(new Request(['id' => '0'], [], ['REQUEST_METHOD' => 'GET'], [], []), []);
        self::assertSame('.fan-stats { color: pink; }', ob_get_clean());
    }

    /**
     * A page loses its comments and what Luster can't show before it's translated,
     * and the preview says both before it's ticked. A file that imports downloads as
     * it would be saved; one that can't downloads as the owner wrote it.
     *
     * @runInSeparateProcess
     */
    public function testThePreviewSaysWhatATranslationTookOut(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'templates/display/stats.php'            => "<!-- my notes -->\n<p>{member_count}</p>{if_fff_badge}{fff_badge}{/if_fff_badge}",
            'templates/display/collective-stats.php' => "<!-- keep me -->\n<p>{owned_count} {nonsense}</p>",
        ]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString('Comments removed (Fanatically never showed them).', $page);
        self::assertStringContainsString("Leaves out what Luster can't show: the FansFansFans badge.", $page);

        $download = function (string $path) use ($controller): string {
            ob_start();
            $controller->templateDownload(new Request(['id' => (string) $this->rowOf($path)], [], ['REQUEST_METHOD' => 'GET'], [], []), []);
            return (string) ob_get_clean();
        };
        self::assertSame("\n<p>{stat_approved}</p>", $download('templates/display/stats.php'));
        self::assertSame("<!-- keep me -->\n<p>{owned_count} {nonsense}</p>", $download('templates/display/collective-stats.php'));
    }

    /**
     * A form page's success message comes out, and the preview shows its words
     * (no HTML, cut short when long, at most three) before it's ticked, plus the
     * note that Update and Reset templates only cover their first step. The
     * download is the translation, Luster's form and all.
     *
     * @runInSeparateProcess
     */
    public function testThePreviewShowsTheFormMessagesTakenOut(): void
    {
        $long       = str_repeat('So glad you came. ', 30);
        $controller = $this->makeController();
        $this->upload($controller, [
            'templates/display/join.php'     => "<div>{if_success}\n  <p>Thanks for <b>joining</b> {title}!</p>\n{/if_success}{if_form}{form}{/if_form}</div>",
            'templates/display/update.php'   => '<div>{form}</div>'
                . '{if_success}<p>' . $long . '</p>{/if_success}{if_success}b{/if_success}{if_success}c{/if_success}{if_success}d{/if_success}',
            'templates/display/lostpass.php' => '<div>{form}</div>',
        ]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString(
            "Takes out your thank-you message for after someone joins, because Luster shows its own message there: \u{201C}Thanks for joining {title}!\u{201D}",
            $page,
        );
        $cut = rtrim(mb_substr(trim($long), 0, 297)) . '...';
        self::assertStringContainsString("Takes out your message for after someone's update is saved, because Luster shows its own message there: \u{201C}" . $cut . "\u{201D}", $page);
        self::assertStringContainsString("\u{2026}and 1 more like it.", $page);
        self::assertStringContainsString("Luster's Update template is only the sign-in step.", $page);
        self::assertStringContainsString("Luster's Reset template is only the step where someone asks for the email.", $page);
        // The saved preview keeps the words cut short, never the whole message.
        self::assertStringNotContainsString(trim($long), json_encode($this->meta(), JSON_THROW_ON_ERROR));

        ob_start();
        $controller->templateDownload(new Request(['id' => (string) $this->rowOf('templates/display/join.php')], [], ['REQUEST_METHOD' => 'GET'], [], []), []);
        $download = (string) ob_get_clean();
        self::assertSame('<div>' . FanaticallyTemplateTranslator::formBlock('join_form_template') . '</div>', $download);
    }

    // -----------------------------------------------------------------------
    // Affiliates: one page joined from two files, decided per listing (5B-3b)
    // -----------------------------------------------------------------------

    private const AFF_STOCK_PAGE = "<div class=\"fan-affiliates-page\">{if_affiliates}{affiliates}{/if_affiliates}{if_no_affiliates}{no_affiliates}{/if_no_affiliates}{apply_button}{apply_form}</div>";
    private const AFF_STOCK_ITEM = '<div class="affiliate-item">{if_image}<a href="{affiliate_url}">{affiliate_image}</a>{/if_image}{if_text}<a href="{affiliate_url}">{affiliate_name}</a>{/if_text}</div>';
    private const AFF_SITE_PAGE  = '<section class="site">{affiliates}{apply_button}</section>';

    /** What the translator makes of these two halves, so the tests say what's saved. */
    private static function composed(?string $page, ?string $item): string
    {
        return (new FanaticallyTemplateTranslator())->composeAffiliates($page, $item)->translatedContent;
    }

    /**
     * A whole site whose site-wide affiliates.php is changed, with every kind of
     * listing folder (the design's table):
     * - Moon: its own changed affiliates.php (with the site-wide item, here the default)
     * - Star: only its own changed affiliate-item.php (inside the site-wide page)
     * - Sun:  only Fanatically's default affiliate-item.php
     * - Sky:  Fanatically's default affiliates.php and affiliate-item.php
     * - Dim:  an affiliates.php that can't come over
     *
     * @param array<string, string> $more more files for the ZIP
     * @return array<string, int>
     */
    private function affiliatesSite(ImportController $controller, array $more = []): array
    {
        $ids = [];
        foreach (['Moon', 'Star', 'Sun', 'Sky', 'Dim'] as $name) {
            $ids[$name] = $this->addListing($name, 'https://site.net/' . strtolower($name) . '/');
        }
        $this->upload($controller, $more + [
            'fanatically/admin/default-templates/display/affiliates.php'     => self::AFF_STOCK_PAGE,
            'fanatically/admin/default-templates/display/affiliate-item.php' => self::AFF_STOCK_ITEM,
            'fanatically/templates/display/affiliates.php'                   => self::AFF_SITE_PAGE,
            'moon/templates/affiliates.php'                                  => '<ul class="moon">{affiliates}</ul>',
            'star/templates/affiliate-item.php'                              => '<b>{affiliate_name}</b>',
            'sun/templates/affiliate-item.php'                               => self::AFF_STOCK_ITEM,
            'sky/templates/affiliates.php'                                   => self::AFF_STOCK_PAGE,
            'sky/templates/affiliate-item.php'                               => self::AFF_STOCK_ITEM,
            'dim/templates/affiliates.php'                                   => '{affiliates}{affiliate_email}',
        ]);
        $this->matchFolders($controller, ['moon' => $ids['Moon'], 'star' => $ids['Star'], 'sun' => $ids['Sun'], 'sky' => $ids['Sky'], 'dim' => $ids['Dim']]);

        return $ids;
    }

    /**
     * Each listing gets the affiliates page Fanatically showed it, joined from its
     * own files and the site-wide ones: its own row, the site-wide one (inherited),
     * or a pin.
     *
     * @runInSeparateProcess
     */
    public function testEachListingsAffiliatesPageIsMadeFromItsOwnAndTheSiteWideFiles(): void
    {
        $controller = $this->makeController();
        $ids        = $this->affiliatesSite($controller);
        $page       = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertStringContainsString("Won't reach Sky: its folder had Fanatically's standard Affiliates", $page);
        self::assertStringContainsString("Won't reach Dim: its folder's Affiliates can't come over", $page);
        self::assertStringNotContainsString("Won't reach Sun", $page, 'Sun showed the site-wide page');
        self::assertStringNotContainsString("Won't reach Star", $page);
        self::assertStringContainsString("Made of your affiliates.php (the site-wide one), with your affiliate-item.php in this folder for each affiliate.", $page);
        self::assertStringContainsString("Made of your affiliates.php in this folder, with Luster's own layout for each affiliate.", $page);

        $this->submit($controller, [
            $this->rowOf('fanatically/templates/display/affiliates.php'),
            $this->rowOf('moon/templates/affiliates.php'),
            $this->rowOf('star/templates/affiliate-item.php'),
            $this->rowOf('sun/templates/affiliate-item.php'),
        ]);

        $column = 'affiliates_section_template';
        self::assertSame(self::composed(self::AFF_SITE_PAGE, null), $this->setting('listing_default_' . $column));
        self::assertSame(self::composed('<ul class="moon">{affiliates}</ul>', null), $this->listingTemplate($ids['Moon'], $column));
        self::assertSame(self::composed(self::AFF_SITE_PAGE, '<b>{affiliate_name}</b>'), $this->listingTemplate($ids['Star'], $column));
        self::assertFalse($this->listingTemplate($ids['Sun'], $column), 'The same as the site-wide page: Sun just inherits it');
        self::assertSame(TemplateRescueScope::standardText($column), $this->listingTemplate($ids['Sky'], $column), 'All defaults: pinned to Luster\'s standard');
        self::assertSame(TemplateRescueScope::standardText($column), $this->listingTemplate($ids['Dim'], $column), 'Can\'t come over: keeps what it shows now');
    }

    /**
     * A folder with only Fanatically's default item, under a changed site-wide page
     * and a changed site-wide item, showed the site-wide page with the default item:
     * not the site-wide page, and not Luster's standard. So it's the listing's own
     * row, carried by a file that wasn't changed, and the preview says so.
     *
     * @runInSeparateProcess
     */
    public function testADefaultItemUnderAChangedSiteWideItemIsTheListingsOwnPage(): void
    {
        $controller = $this->makeController();
        $ids        = $this->affiliatesSite($controller, ['fanatically/templates/display/affiliate-item.php' => '<em>{affiliate_name}</em>']);
        $page       = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertStringNotContainsString("Won't reach Sun", $page);
        self::assertStringContainsString("You didn't change this file: the page comes over because of the other part.", $page);
        self::assertStringContainsString('>default</span>', $page);
        $defaults = (string) strstr($page, "Fanatically's own defaults");
        self::assertStringNotContainsString('sun/templates/affiliate-item.php', $defaults, 'It carries a page that comes over, so it isn\'t one of the defaults Luster keeps its own for');

        $this->submit($controller, [$this->rowOf('fanatically/templates/display/affiliates.php'), $this->rowOf('sun/templates/affiliate-item.php')]);

        self::assertSame(self::composed(self::AFF_SITE_PAGE, '<em>{affiliate_name}</em>'), $this->setting('listing_default_affiliates_section_template'));
        self::assertSame(self::composed(self::AFF_SITE_PAGE, null), $this->listingTemplate($ids['Sun'], 'affiliates_section_template'));
    }

    /**
     * The site-wide page shows {affiliates_list}, so no item is ever
     * drawn. A folder's item that can't be read, or can't come over, changes nothing:
     * no pin, no refusal, and the listings inherit the site-wide page.
     *
     * @runInSeparateProcess
     */
    public function testAnItemItsPageNeverUsesNeitherBlocksNorPins(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $star       = $this->addListing('Star', 'https://site.net/star/');
        $this->upload($controller, [
            'templates/display/affiliates.php' => '<div class="site">{affiliates_list}{apply_button}</div>',
            'moon/templates/affiliate-item.php' => "<b>\x01</b>",
            'star/templates/affiliate-item.php' => '<b>{affiliate_email}</b>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon, 'star' => $star]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertStringNotContainsString("Won't reach", $page);
        self::assertStringContainsString('never used this file, so it doesn\'t change anything', $page, 'The unreadable item is named, not counted');
        self::assertStringContainsString("so your affiliate-item.php in this folder isn't used", $page);
        self::assertStringContainsString('Comes out the same as the site-wide one.', $page);

        $this->submit($controller, [$this->rowOf('templates/display/affiliates.php')]);

        self::assertSame(self::composed('<div class="site">{affiliates_list}{apply_button}</div>', null), $this->setting('listing_default_affiliates_section_template'));
        self::assertFalse($this->listingTemplate($moon, 'affiliates_section_template'));
        self::assertFalse($this->listingTemplate($star, 'affiliates_section_template'));
    }

    /**
     * A folder's item goes inside its affiliates.php's row, so it isn't listed to
     * copy by hand, unless the page it's part of can't come over: then both are.
     *
     * @runInSeparateProcess
     */
    public function testAnItemJoinedToItsPageIsOnlyCopiedByHandWithIt(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $star       = $this->addListing('Star', 'https://site.net/star/');
        $this->upload($controller, [
            'moon/templates/affiliates.php'     => '<ul>{affiliates}</ul>',
            'moon/templates/affiliate-item.php' => '<li>{affiliate_name}</li>',
            'star/templates/affiliates.php'     => '<ul>{affiliates}</ul>',
            'star/templates/affiliate-item.php' => '<li>{affiliate_email}</li>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon, 'star' => $star]);
        $page     = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        $copySect = substr($page, (int) strpos($page, 'Copy by hand (download to adapt)'));

        self::assertStringNotContainsString('moon/templates/affiliate-item.php', $copySect, 'It comes over inside Moon\'s page');
        self::assertStringContainsString('star/templates/affiliates.php', $copySect);
        self::assertStringContainsString('star/templates/affiliate-item.php', $copySect, 'Both of Star\'s files are there to copy');
        self::assertStringContainsString('Its affiliate-item.php uses {affiliate_email}, which Luster has no match for.', $copySect);

        $this->submit($controller, [$this->rowOf('moon/templates/affiliates.php')]);
        self::assertSame(self::composed('<ul>{affiliates}</ul>', '<li>{affiliate_name}</li>'), $this->listingTemplate($moon, 'affiliates_section_template'));
    }

    /**
     * The files a page was made from must still be there, unchanged, when it's
     * imported. One that's gone isn't quietly swapped for the site-wide or default
     * one: nothing is imported, and the damaged preview is thrown away.
     *
     * @dataProvider affiliatesPartsGoneOrChanged
     * @runInSeparateProcess
     */
    public function testAPartGoneOrChangedSinceThePreviewImportsNothing(string $how): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'templates/display/affiliate-item.php' => '<i>{affiliate_name}</i>',
            'moon/templates/affiliates.php'        => '<ul>{affiliates}</ul>',
            'moon/templates/affiliate-item.php'    => '<li>{affiliate_name}</li>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);
        $form = $this->formFor($controller, [$this->rowOf('moon/templates/affiliates.php')]);

        // Change the saved texts the way a damaged preview would be.
        $path  = $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.entries';
        $lines = file($path);
        self::assertIsArray($lines);
        foreach ($lines as $i => $line) {
            $entry = json_decode($line, true);
            if (($entry['path'] ?? '') === 'moon/templates/affiliate-item.php') {
                if ($how === 'gone') {
                    $entry['kind'] = 'members.php'; // no longer an affiliates half
                } else {
                    $entry['content'] = '<li>{affiliate_url}</li>';
                }
                $lines[$i] = json_encode($entry) . "\n";
            }
        }
        file_put_contents($path, implode('', $lines));

        $this->post($controller, $form);

        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertFalse($this->listingTemplate($moon, 'affiliates_section_template'));
        self::assertSame('Nothing was imported, because the saved preview is incomplete or damaged. Upload the ZIP again.', $_SESSION['lstr_flash_error'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function affiliatesPartsGoneOrChanged(): array
    {
        return ['gone' => ['gone'], 'changed' => ['changed']];
    }

    // -----------------------------------------------------------------------
    // The collective affiliates and codes pages (5B-3c)
    // -----------------------------------------------------------------------

    private const CODES_SITE_PAGE = '<div class="mine-codes"><p>Link back to <a href="{listing_url}">{subject}</a> at {title}.</p>{codes_list}{no_codes}{donation_button}{donation_form}</div>';

    private const COLLECTIVE_DESTINATIONS = [
        'site:listing_default_affiliates_section_template',
        'site:collective_affiliates_section_template',
        'site:listing_default_codes_template',
        'site:collective_codes_template',
    ];

    /** What the translator makes of a codes page, so the tests say what's saved. */
    private static function codesPage(string $source): string
    {
        return (new FanaticallyTemplateTranslator())->translate('templates/display/codes.php', 'display', $source)->translatedContent;
    }

    /** Which row the preview offers for a destination, or null when it isn't offered. */
    private function offeredFor(ImportController $controller, string $destination): ?int
    {
        $page = $this->previewPage($controller);
        preg_match_all('~name="pick\[' . preg_quote($destination, '~') . '\]" value="(\d+)"~', $page, $m);

        return $m[1] === [] ? null : (int) $m[1][0];
    }

    /**
     * With no collective version in the ZIP, Fanatically's collective affiliates and
     * codes pages showed the site-wide ones. Luster's collective pages don't use
     * Global Templates, so each site-wide file is offered for both, picked on its
     * own: each saved with its own history, and only what's ticked.
     *
     * @dataProvider collectivePicks
     * @param list<string> $picked
     * @runInSeparateProcess
     */
    public function testASiteWidePageWithNoCollectiveVersionIsOfferedForBothPlaces(array $picked): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/affiliates.php' => self::AFF_SITE_PAGE,
            'fanatically/templates/display/codes.php'      => self::CODES_SITE_PAGE,
        ]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString("Fanatically's collective affiliates page showed your site-wide affiliates page too, since your ZIP has no collective version of it.", $page);
        self::assertStringContainsString("Fanatically's collective codes page showed your site-wide codes page too", $page);
        self::assertStringContainsString("On your collective codes page, {title} and {subject} show your website's name, where Fanatically showed nothing (there's no listing there). {listing_url} is still empty there, as it was.", $page);
        self::assertSame(1, substr_count($page, "On your collective codes page"), 'Said once, on the collective codes row only');

        $this->post($controller, $this->formForDestinations($controller, $picked));

        $expected = [
            'site:listing_default_affiliates_section_template' => self::composed(self::AFF_SITE_PAGE, null),
            'site:collective_affiliates_section_template'      => self::composed(self::AFF_SITE_PAGE, null),
            'site:listing_default_codes_template'              => self::codesPage(self::CODES_SITE_PAGE),
            'site:collective_codes_template'                   => self::codesPage(self::CODES_SITE_PAGE),
        ];
        $history = [];
        foreach ($expected as $dest => $text) {
            $key = substr($dest, 5);
            self::assertSame(in_array($dest, $picked, true) ? $text : false, $this->setting($key), $key);
            if (in_array($dest, $picked, true)) {
                $history[] = [
                    'fanlisting_id' => str_starts_with($key, 'listing_default_') ? TemplateRevisionRepo::GLOBAL_DEFAULTS_ID : TemplateRevisionRepo::COLLECTIVE_ID,
                    'template_key'  => $key,
                ];
            }
        }
        usort($history, static fn(array $a, array $b): int => strcmp($a['template_key'], $b['template_key']));
        self::assertSame($history, $this->pdo->query('SELECT fanlisting_id, template_key FROM lstr_template_revisions ORDER BY template_key')->fetchAll());
        self::assertStringContainsString(sprintf('Imported %d templates', count($picked)), (string) ($_SESSION['lstr_flash_success'] ?? ''));
    }

    /** @return array<string, array{list<string>}> */
    public static function collectivePicks(): array
    {
        return [
            'Global Templates only' => [['site:listing_default_affiliates_section_template', 'site:listing_default_codes_template']],
            'the collective only'   => [['site:collective_affiliates_section_template', 'site:collective_codes_template']],
            'both'                  => [self::COLLECTIVE_DESTINATIONS],
        ];
    }

    /**
     * A collective version of a page is the collective page's own row, and the
     * site-wide file then goes to its Global Template only.
     *
     * @runInSeparateProcess
     */
    public function testACollectiveVersionIsTheCollectivePagesOwnRow(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/affiliates.php'            => self::AFF_SITE_PAGE,
            'fanatically/templates/display/codes.php'                 => self::CODES_SITE_PAGE,
            'fanatically/templates/display/collective-affiliates.php' => '<div class="coll">{affiliates_list}</div>',
            'fanatically/templates/display/collective-codes.php'      => '<div class="coll">{codes_list}</div>',
        ]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringNotContainsString('since your ZIP has no collective version of it', $page);
        self::assertStringContainsString('Made of your collective-affiliates.php, which shows a plain list of links.', $page);
        self::assertSame($this->rowOf('fanatically/templates/display/collective-affiliates.php'), $this->offeredFor($controller, 'site:collective_affiliates_section_template'));
        self::assertSame($this->rowOf('fanatically/templates/display/collective-codes.php'), $this->offeredFor($controller, 'site:collective_codes_template'));

        $this->post($controller, $this->formForDestinations($controller, self::COLLECTIVE_DESTINATIONS));

        self::assertSame(self::composed(self::AFF_SITE_PAGE, null), $this->setting('listing_default_affiliates_section_template'));
        self::assertSame(self::composed('<div class="coll">{affiliates_list}</div>', null), $this->setting('collective_affiliates_section_template'));
        self::assertSame(self::codesPage(self::CODES_SITE_PAGE), $this->setting('listing_default_codes_template'));
        self::assertSame(self::codesPage('<div class="coll">{codes_list}</div>'), $this->setting('collective_codes_template'));
    }

    /**
     * Each half of the collective affiliates page is looked up on its own: with only
     * a collective-affiliate-item.php, it's the site-wide page around that item.
     *
     * @runInSeparateProcess
     */
    public function testOnlyACollectiveItemIsTheSiteWidePageAroundIt(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/affiliates.php'                => self::AFF_SITE_PAGE,
            'fanatically/templates/display/affiliate-item.php'            => '<em>{affiliate_name}</em>',
            'fanatically/templates/display/collective-affiliate-item.php' => '<b>{affiliate_name}</b>',
        ]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString('Made of your affiliates.php (the site-wide one), with your collective-affiliate-item.php for each affiliate.', $page);
        self::assertSame($this->rowOf('fanatically/templates/display/collective-affiliate-item.php'), $this->offeredFor($controller, 'site:collective_affiliates_section_template'));

        $this->post($controller, $this->formForDestinations($controller, ['site:listing_default_affiliates_section_template', 'site:collective_affiliates_section_template']));

        self::assertSame(self::composed(self::AFF_SITE_PAGE, '<em>{affiliate_name}</em>'), $this->setting('listing_default_affiliates_section_template'));
        self::assertSame(self::composed(self::AFF_SITE_PAGE, '<b>{affiliate_name}</b>'), $this->setting('collective_affiliates_section_template'));
    }

    /**
     * An unchanged collective version still decides the collective page: the
     * site-wide file never takes its place. An unchanged collective-codes.php leaves
     * Luster's collective codes page alone. An unchanged collective-affiliates.php
     * around a changed site-wide item is Luster's own page around that item, and
     * the preview says the file wasn't changed.
     *
     * @runInSeparateProcess
     */
    public function testAnUnchangedCollectiveVersionStillDecidesTheCollectivePage(): void
    {
        $stockCodes = '<div class="fan-codes-page fan-collective-codes">{codes_list}{no_codes}</div>';
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/admin/default-templates/display/collective-affiliates.php' => self::AFF_STOCK_PAGE,
            'fanatically/admin/default-templates/display/collective-codes.php'      => $stockCodes,
            'fanatically/templates/display/collective-affiliates.php'               => self::AFF_STOCK_PAGE,
            'fanatically/templates/display/collective-codes.php'                    => $stockCodes,
            'fanatically/templates/display/affiliates.php'                          => self::AFF_SITE_PAGE,
            'fanatically/templates/display/affiliate-item.php'                      => '<em>{affiliate_name}</em>',
            'fanatically/templates/display/codes.php'                               => self::CODES_SITE_PAGE,
        ]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertNull($this->offeredFor($controller, 'site:collective_codes_template'), 'The collective codes page showed Fanatically\'s own, so Luster keeps its own');
        self::assertStringContainsString('fanatically/templates/display/collective-codes.php', (string) strstr($page, "Fanatically's own defaults"));
        self::assertSame($this->rowOf('fanatically/templates/display/collective-affiliates.php'), $this->offeredFor($controller, 'site:collective_affiliates_section_template'));
        self::assertStringContainsString("Made of Fanatically's default collective-affiliates.php, with your affiliate-item.php (the site-wide one) for each affiliate. You didn't change this file: the page comes over because of the other part.", $page);

        $this->post($controller, $this->formForDestinations($controller, [
            'site:listing_default_affiliates_section_template',
            'site:collective_affiliates_section_template',
            'site:listing_default_codes_template',
        ]));

        self::assertSame(self::composed(null, '<em>{affiliate_name}</em>'), $this->setting('collective_affiliates_section_template'));
        self::assertSame(self::composed(self::AFF_SITE_PAGE, '<em>{affiliate_name}</em>'), $this->setting('listing_default_affiliates_section_template'));
        self::assertSame(self::codesPage(self::CODES_SITE_PAGE), $this->setting('listing_default_codes_template'));
        self::assertFalse($this->setting('collective_codes_template'));
    }

    /**
     * A collective version that can't be read, or can't come over, leaves the
     * collective page alone: Luster can't tell what it showed, so the site-wide file
     * isn't offered for it. Only an unreadable collective item that its page never
     * draws changes nothing, and then the site-wide page is offered for it as usual.
     *
     * @dataProvider collectiveVersionsThatCantComeOver
     * @param array<string, string> $files
     * @runInSeparateProcess
     */
    public function testACollectiveVersionThatCantComeOverLeavesTheCollectivePageAlone(array $files, string $destination, ?string $offered): void
    {
        $controller = $this->makeController();
        $this->upload($controller, $files);

        self::assertSame($offered === null ? null : $this->rowOf($offered), $this->offeredFor($controller, $destination));
        self::assertNotNull($this->offeredFor($controller, str_replace('site:collective_', 'site:listing_default_', $destination)), 'The site-wide file still goes to its Global Template');
    }

    /** @return array<string, array{array<string, string>, string, ?string}> */
    public static function collectiveVersionsThatCantComeOver(): array
    {
        $site = 'fanatically/templates/display/';

        return [
            'an unreadable collective-codes.php' => [
                [$site . 'codes.php' => self::CODES_SITE_PAGE, $site . 'collective-codes.php' => "<p>\x01</p>"],
                'site:collective_codes_template', null,
            ],
            'a collective-codes.php that can\'t come over' => [
                [$site . 'codes.php' => self::CODES_SITE_PAGE, $site . 'collective-codes.php' => '{codes_list}{codes_list}'],
                'site:collective_codes_template', null,
            ],
            'an unreadable collective-affiliates.php' => [
                [$site . 'affiliates.php' => self::AFF_SITE_PAGE, $site . 'collective-affiliates.php' => "<p>\x01</p>"],
                'site:collective_affiliates_section_template', null,
            ],
            'an unreadable collective item the page draws' => [
                [$site . 'affiliates.php' => self::AFF_SITE_PAGE, $site . 'collective-affiliate-item.php' => "<p>\x01</p>"],
                'site:collective_affiliates_section_template', null,
            ],
            'an unreadable collective item the page never draws' => [
                [$site . 'affiliates.php' => '<div>{affiliates_list}</div>', $site . 'collective-affiliate-item.php' => "<p>\x01</p>"],
                'site:collective_affiliates_section_template', $site . 'affiliates.php',
            ],
        ];
    }

    /**
     * A Global Template waiting for its folders doesn't hold up the collective
     * page: that one imports alone, and pins no listing.
     *
     * @runInSeparateProcess
     */
    public function testTheCollectivePageImportsWhileItsGlobalTemplateWaits(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'fanatically/templates/display/affiliates.php' => self::AFF_SITE_PAGE,
            'moon/templates/affiliates.php'                => '<ul class="moon">{affiliates}</ul>',
        ]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertNull($this->offeredFor($controller, 'site:listing_default_affiliates_section_template'), 'It waits for the folder matches');
        self::assertStringContainsString('Save the folder matches first', $page);

        $this->post($controller, $this->formForDestinations($controller, ['site:collective_affiliates_section_template']));

        self::assertSame(self::composed(self::AFF_SITE_PAGE, null), $this->setting('collective_affiliates_section_template'));
        self::assertFalse($this->setting('listing_default_affiliates_section_template'));
        self::assertFalse($this->listingTemplate($moon, 'affiliates_section_template'), 'No pin: no listing shows the collective page');
        self::assertSame([['fanlisting_id' => TemplateRevisionRepo::COLLECTIVE_ID, 'template_key' => 'collective_affiliates_section_template']],
            $this->pdo->query('SELECT fanlisting_id, template_key FROM lstr_template_revisions')->fetchAll());
    }

    /**
     * One file picked for both places, and either place changed since the preview:
     * nothing is saved in either, history and all.
     *
     * @dataProvider collectiveOrGlobal
     * @runInSeparateProcess
     */
    public function testEitherPlaceChangedSinceThePreviewSavesNeither(string $changedKey, string $label): void
    {
        $controller = $this->makeController();
        $this->upload($controller, ['fanatically/templates/display/codes.php' => self::CODES_SITE_PAGE]);
        $form = $this->formForDestinations($controller, ['site:listing_default_codes_template', 'site:collective_codes_template']);

        // Another admin saves one of them after the preview was shown.
        $this->pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('{$changedKey}', '<p>mine</p>')");
        $this->post($controller, $form);

        self::assertContains('ROLLBACK', $this->pdo->statements);
        foreach (['listing_default_codes_template', 'collective_codes_template'] as $key) {
            self::assertSame($key === $changedKey ? '<p>mine</p>' : false, $this->setting($key), $key);
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_template_revisions')->fetchColumn());
        self::assertStringContainsString('Nothing was imported, because something changed since the preview: ' . $label, (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /** @return array<string, array{string, string}> */
    public static function collectiveOrGlobal(): array
    {
        return [
            'the Global Template' => ['listing_default_codes_template', 'Global Templates: Codes'],
            'the collective page' => ['collective_codes_template', 'Collective: Codes'],
        ];
    }

    /**
     * The files the collective page was made from must still be there, unchanged,
     * when it's imported, and so must the absence of a collective version that made
     * a site-wide page the collective one. Otherwise nothing is imported, and the
     * damaged preview is thrown away.
     *
     * @dataProvider collectivePartsGoneOrChanged
     * @param array<string, string> $files
     * @param array<string, string> $damage what the damaged file's saved entry says instead
     * @runInSeparateProcess
     */
    public function testACollectivePartGoneOrChangedSinceThePreviewImportsNothing(array $files, string $damaged, array $damage): void
    {
        $controller = $this->makeController();
        $this->upload($controller, $files);
        $form = $this->formForDestinations($controller, ['site:collective_affiliates_section_template']);

        $path  = $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.entries';
        $lines = file($path);
        self::assertIsArray($lines);
        foreach ($lines as $i => $line) {
            $entry = json_decode($line, true);
            if (($entry['path'] ?? '') === $damaged) {
                $lines[$i] = json_encode($damage + $entry) . "\n";
            }
        }
        file_put_contents($path, implode('', $lines));

        $this->post($controller, $form);

        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertFalse($this->setting('collective_affiliates_section_template'));
        self::assertSame('Nothing was imported, because the saved preview is incomplete or damaged. Upload the ZIP again.', $_SESSION['lstr_flash_error'] ?? null);
    }

    /** @return array<string, array{array<string, string>, string, array<string, string>}> */
    public static function collectivePartsGoneOrChanged(): array
    {
        $site = 'fanatically/templates/display/';

        return [
            'the site-wide item under a collective page, changed' => [
                [$site . 'collective-affiliates.php' => '<ul>{affiliates}</ul>', $site . 'affiliate-item.php' => '<i>{affiliate_name}</i>'],
                $site . 'affiliate-item.php',
                ['content' => '<i>{affiliate_url}</i>'],
            ],
            'a collective version appearing beside the site-wide page' => [
                [$site . 'affiliates.php' => self::AFF_SITE_PAGE, $site . 'members.php' => '<p>{members}</p>'],
                $site . 'members.php',
                ['level' => 'collective', 'kind' => 'affiliate-item.php', 'content' => '<b>{affiliate_name}</b>'],
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // The owned pages: one item file draws both (5B-4a)
    // -----------------------------------------------------------------------

    private const OWNED_PAGE = '<section class="mine">{content}</section>';
    private const OWNED_ITEM = '<p class="row">{listing_subject}{if_current} ({member_count}){/if_current}</p>';

    /** What the translator makes of an owned page's halves, so the tests say what's saved. */
    private static function ownedPage(string $view, ?string $page, ?string $item): string
    {
        return (new FanaticallyTemplateTranslator())->composeOwned($view, $page, $item)->translatedContent;
    }

    /**
     * With no owned page file of the owner's, their owned-listing-item.php is what
     * both of Fanatically's owned pages showed their own way: its row carries both,
     * each with its own translation, picked and saved on its own (C19).
     *
     * @dataProvider ownedPicks
     * @param list<string> $picked
     * @runInSeparateProcess
     */
    public function testAnItemWithNoPageOfItsOwnCarriesBothOwnedPages(array $picked): void
    {
        $controller = $this->makeController();
        $this->upload($controller, ['fanatically/templates/display/owned-listing-item.php' => self::OWNED_ITEM]);
        $row  = $this->rowOf('fanatically/templates/display/owned-listing-item.php');
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertSame($row, $this->offeredFor($controller, 'site:owned_template'));
        self::assertSame($row, $this->offeredFor($controller, 'site:past_owned_template'));
        self::assertStringContainsString("Your owned page, made of Luster's own owned page, with your owned-listing-item.php (the site-wide one) for each fanlisting.", $page);
        self::assertStringContainsString("Your past page, made of Luster's own past page, with your owned-listing-item.php (the site-wide one) for each fanlisting.", $page);
        $meta = json_encode($this->meta(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('{each_current}', $meta, 'The saved preview keeps fingerprints, not the texts');

        $this->post($controller, $this->formForDestinations($controller, $picked));

        $expected = [
            'site:owned_template'      => self::ownedPage('owned', null, self::OWNED_ITEM),
            'site:past_owned_template' => self::ownedPage('past', null, self::OWNED_ITEM),
        ];
        self::assertNotSame($expected['site:owned_template'], $expected['site:past_owned_template']);
        foreach ($expected as $dest => $text) {
            self::assertSame(in_array($dest, $picked, true) ? $text : false, $this->setting(substr($dest, 5)), $dest);
        }
        self::assertSame(count($picked), (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_template_revisions WHERE fanlisting_id = ' . TemplateRevisionRepo::COLLECTIVE_ID)->fetchColumn());
        self::assertStringContainsString(sprintf('Imported %d template', count($picked)), (string) ($_SESSION['lstr_flash_success'] ?? ''));
    }

    /** @return array<string, array{list<string>}> */
    public static function ownedPicks(): array
    {
        return [
            'the owned page only' => [['site:owned_template']],
            'the past page only'  => [['site:past_owned_template']],
            'both'                => [['site:owned_template', 'site:past_owned_template']],
        ];
    }

    /**
     * A changed owned page carries its page, with the item in it; the item still
     * carries the past page, which has no file of the owner's. A file can be part of
     * one page and carry another.
     *
     * @runInSeparateProcess
     */
    public function testAPageCarriesItselfAndTheItemCarriesTheOtherPage(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/owned-listings.php'     => self::OWNED_PAGE,
            'fanatically/templates/display/owned-listing-item.php' => self::OWNED_ITEM,
        ]);
        $pageRow = $this->rowOf('fanatically/templates/display/owned-listings.php');
        $itemRow = $this->rowOf('fanatically/templates/display/owned-listing-item.php');
        $page    = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertSame($pageRow, $this->offeredFor($controller, 'site:owned_template'));
        self::assertSame($itemRow, $this->offeredFor($controller, 'site:past_owned_template'));
        self::assertStringContainsString('Its owned page comes over as part of fanatically/templates/display/owned-listings.php.', $page);

        $this->post($controller, $this->formForDestinations($controller, ['site:owned_template', 'site:past_owned_template']));

        self::assertSame(self::ownedPage('owned', self::OWNED_PAGE, self::OWNED_ITEM), $this->setting('owned_template'));
        self::assertSame(self::ownedPage('past', null, self::OWNED_ITEM), $this->setting('past_owned_template'));
    }

    /**
     * Fanatically's owned pages always used a collective version over the site-wide
     * file. The site-wide file it replaced was never shown: listed, never imported
     * (C20); a site-wide file still used by the other page stays in it.
     *
     * @runInSeparateProcess
     */
    public function testACollectiveVersionWinsAndTheFileItReplacedWasNeverShown(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/owned-listings.php'                => '<div class="old">{content}</div>',
            'fanatically/templates/display/collective-owned-listings.php'     => self::OWNED_PAGE,
            'fanatically/templates/display/owned-listing-item.php'            => '<i>{listing_title}</i>',
            'fanatically/templates/display/collective-owned-listings-past.php' => '<div class="past">{content}</div>',
        ]);
        $page     = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        $copySect = substr($page, (int) strpos($page, 'Copy by hand (download to adapt)'));

        self::assertSame($this->rowOf('fanatically/templates/display/collective-owned-listings.php'), $this->offeredFor($controller, 'site:owned_template'));
        self::assertSame($this->rowOf('fanatically/templates/display/collective-owned-listings-past.php'), $this->offeredFor($controller, 'site:past_owned_template'));
        self::assertStringContainsString('fanatically/templates/display/owned-listings.php', $copySect);
        self::assertStringContainsString('Fanatically never showed this file: your collective-owned-listings.php is used instead.', $copySect);
        // The site-wide item is part of both pages, as each one's line says.
        self::assertStringContainsString('Your owned page, made of your collective-owned-listings.php, with your owned-listing-item.php (the site-wide one) for each fanlisting.', $page);
        self::assertStringContainsString('Your past page, made of your collective-owned-listings-past.php, with your owned-listing-item.php (the site-wide one) for each fanlisting.', $page);
        self::assertStringNotContainsString('fanatically/templates/display/owned-listing-item.php', $copySect, 'It comes over inside both pages');

        $this->post($controller, $this->formForDestinations($controller, ['site:owned_template', 'site:past_owned_template']));

        self::assertSame(self::ownedPage('owned', self::OWNED_PAGE, '<i>{listing_title}</i>'), $this->setting('owned_template'));
        self::assertSame(self::ownedPage('past', '<div class="past">{content}</div>', '<i>{listing_title}</i>'), $this->setting('past_owned_template'));
    }

    /**
     * A collective version that can't be read means Luster can't tell what that page
     * showed: the page isn't offered, and the site-wide file isn't used instead. The
     * other page, which doesn't use it, still comes over.
     *
     * @runInSeparateProcess
     */
    public function testAnUnreadableCollectiveVersionLeavesItsPageAlone(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/owned-listings.php'            => self::OWNED_PAGE,
            'fanatically/templates/display/collective-owned-listings.php' => "<p>\x01</p>",
            'fanatically/templates/display/owned-listing-item.php'        => self::OWNED_ITEM,
        ]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertNull($this->offeredFor($controller, 'site:owned_template'));
        self::assertStringContainsString("The collective-owned-listings.php couldn't be read, so Luster can't tell what your owned page looked like.", $page);
        self::assertSame($this->rowOf('fanatically/templates/display/owned-listing-item.php'), $this->offeredFor($controller, 'site:past_owned_template'));
    }

    /**
     * A file either page was made from, changed in the saved preview, and nothing is
     * imported; a page the file no longer carries can't be imported from it either.
     *
     * @dataProvider ownedPartsDamaged
     * @param array<string, string> $damage what the saved entry says instead
     * @runInSeparateProcess
     */
    public function testAnOwnedPartChangedSinceThePreviewImportsNothing(string $damaged, array $damage, string $message): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/owned-listing-item.php' => self::OWNED_ITEM,
            'fanatically/templates/display/members.php'            => '<p>{members}</p>',
        ]);
        $form = $this->formForDestinations($controller, ['site:owned_template', 'site:past_owned_template']);

        $path  = $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.entries';
        $lines = file($path);
        self::assertIsArray($lines);
        foreach ($lines as $i => $line) {
            $entry = json_decode($line, true);
            if (($entry['path'] ?? '') === $damaged) {
                $lines[$i] = json_encode($damage + $entry) . "\n";
            }
        }
        file_put_contents($path, implode('', $lines));

        $this->post($controller, $form);

        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertFalse($this->setting('owned_template'));
        self::assertFalse($this->setting('past_owned_template'));
        self::assertStringContainsString($message, (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /** @return array<string, array{string, array<string, string>, string}> */
    public static function ownedPartsDamaged(): array
    {
        $site = 'fanatically/templates/display/';

        return [
            'the item changed' => [$site . 'owned-listing-item.php', ['content' => '<p>{listing_url}</p>'], 'the saved preview is incomplete or damaged'],
            // The item no longer carries the past page: a past page file appeared.
            'a past page appearing' => [$site . 'members.php', ['kind' => 'owned-listings-past.php', 'content' => '<div>{content}</div>'], 'would come out differently now'],
        ];
    }

    /**
     * A file with two pages downloads the one asked for (?dest=), each as it would be
     * saved, and nothing for a page it doesn't have, or with none named.
     *
     * @runInSeparateProcess
     */
    public function testAFileWithTwoPagesDownloadsTheOneAskedFor(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/owned-listing-item.php' => self::OWNED_ITEM,
            'fanatically/templates/display/stats.php'              => '<p>{title}</p>',
        ]);
        $row  = (string) $this->rowOf('fanatically/templates/display/owned-listing-item.php');
        $get  = function (array $query) use ($controller): array {
            unset($_SESSION['lstr_flash_error']);
            ob_start();
            $response = $controller->templateDownload(new Request($query, [], ['REQUEST_METHOD' => 'GET'], [], []), []);
            return [(string) ob_get_clean(), $response->getRedirectUrl(), $_SESSION['lstr_flash_error'] ?? null];
        };

        self::assertSame(self::ownedPage('owned', null, self::OWNED_ITEM), $get(['id' => $row, 'dest' => 'owned_template'])[0]);
        self::assertSame(self::ownedPage('past', null, self::OWNED_ITEM), $get(['id' => $row, 'dest' => 'past_owned_template'])[0]);
        foreach ([['id' => $row], ['id' => $row, 'dest' => 'codes_template'], ['id' => (string) $this->rowOf('fanatically/templates/display/stats.php'), 'dest' => 'owned_template']] as $query) {
            [$body, $redirect, $error] = $get($query);
            self::assertSame('', $body, json_encode($query));
            self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $redirect);
            self::assertNotNull($error);
        }
    }

    // -----------------------------------------------------------------------
    // The joined page and the wishlist (5B-4b)
    // -----------------------------------------------------------------------

    private const JOINED_PAGE   = '<section class="mine">{if_listings}{content}{/if_listings}{if_no_listings}{no_listings}{/if_no_listings}</section>';
    private const WISHLIST_PAGE = '<section class="wish">{if_items}{content}{/if_items}</section>';
    private const WISHLIST_ITEM = '<p class="w-{type}">{subject}{if_granted} (granted){/if_granted}</p>';

    /**
     * A changed joined.php comes over as the Joined template, with Luster's list
     * where Fanatically's was, saved with its History.
     *
     * @runInSeparateProcess
     */
    public function testAChangedJoinedPageComesOverAsTheJoinedTemplate(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, ['fanatically/templates/display/joined.php' => self::JOINED_PAGE]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertSame($this->rowOf('fanatically/templates/display/joined.php'), $this->offeredFor($controller, 'site:joined_template'));
        self::assertStringContainsString("Your joined page, made of your joined.php (the site-wide one), with Luster's own list in it.", $page);

        $this->post($controller, $this->formForDestinations($controller, ['site:joined_template']));

        self::assertSame((new FanaticallyTemplateTranslator())->composeJoined(self::JOINED_PAGE)->translatedContent, $this->setting('joined_template'));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_template_revisions WHERE fanlisting_id = ' . TemplateRevisionRepo::COLLECTIVE_ID)->fetchColumn());
    }

    /**
     * Fanatically's joined page used collective-joined.php over the site-wide file,
     * which it then never showed (C20).
     *
     * @runInSeparateProcess
     */
    public function testACollectiveJoinedPageWinsOverTheSiteWideOne(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/joined.php'            => '<div class="old">{content}</div>',
            'fanatically/templates/display/collective-joined.php' => self::JOINED_PAGE,
        ]);
        $page     = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        $copySect = substr($page, (int) strpos($page, 'Copy by hand (download to adapt)'));

        self::assertSame($this->rowOf('fanatically/templates/display/collective-joined.php'), $this->offeredFor($controller, 'site:joined_template'));
        self::assertStringContainsString('fanatically/templates/display/joined.php', $copySect);
        self::assertStringContainsString('Fanatically never showed this file: your collective-joined.php is used instead.', $copySect);

        $this->post($controller, $this->formForDestinations($controller, ['site:joined_template']));
        self::assertSame((new FanaticallyTemplateTranslator())->composeJoined(self::JOINED_PAGE)->translatedContent, $this->setting('joined_template'));
    }

    /**
     * A collective-joined.php that can't be read means Luster can't tell what the
     * joined page showed, and the site-wide file isn't used instead.
     *
     * @runInSeparateProcess
     */
    public function testAnUnreadableCollectiveJoinedPageLeavesThePageAlone(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/joined.php'            => self::JOINED_PAGE,
            'fanatically/templates/display/collective-joined.php' => "<p>\x01</p>",
        ]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertNull($this->offeredFor($controller, 'site:joined_template'));
        self::assertStringContainsString('Fanatically never showed this file: your collective-joined.php is used instead.', $page);
    }

    /**
     * With no wishlist.php of the owner's, their wishlist-item.php comes over inside
     * Luster's own wishlist, a copy in each kind's section.
     *
     * @runInSeparateProcess
     */
    public function testAWishlistItemComesOverInsideLustersOwnWishlist(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, ['fanatically/templates/display/wishlist-item.php' => self::WISHLIST_ITEM]);
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertSame($this->rowOf('fanatically/templates/display/wishlist-item.php'), $this->offeredFor($controller, 'site:wishlist_template'));
        self::assertStringContainsString("Your wishlist page, made of Luster's own wishlist page, with your wishlist-item.php (the site-wide one) for each wishlist entry.", $page);

        $this->post($controller, $this->formForDestinations($controller, ['site:wishlist_template']));

        $saved = $this->setting('wishlist_template');
        self::assertSame((new FanaticallyTemplateTranslator())->composeWishlist(null, self::WISHLIST_ITEM)->translatedContent, $saved);
        self::assertStringContainsString('{each_wishlist_item_granted}<p class="w-granted">{item_subject} (granted)</p>{/each_wishlist_item_granted}', (string) $saved);
    }

    /**
     * A wishlist.php carries the page, with the collective item in it: the
     * collective version wins half by half, so the site-wide item was never shown.
     * The collective item comes over as part of the page.
     *
     * @runInSeparateProcess
     */
    public function testAWishlistPageCarriesTheCollectiveItem(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/wishlist.php'                 => self::WISHLIST_PAGE,
            'fanatically/templates/display/wishlist-item.php'            => '<p class="old">{subject}</p>',
            'fanatically/templates/display/collective-wishlist-item.php' => self::WISHLIST_ITEM,
        ]);
        $page     = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        $copySect = substr($page, (int) strpos($page, 'Copy by hand (download to adapt)'));

        self::assertSame($this->rowOf('fanatically/templates/display/wishlist.php'), $this->offeredFor($controller, 'site:wishlist_template'));
        self::assertStringContainsString('Your wishlist page, made of your wishlist.php (the site-wide one), with your collective-wishlist-item.php for each wishlist entry.', $page);
        self::assertStringContainsString('Fanatically never showed this file: your collective-wishlist-item.php is used instead.', $copySect);
        self::assertStringNotContainsString('fanatically/templates/display/collective-wishlist-item.php', $copySect, 'It comes over inside the page');

        $this->post($controller, $this->formForDestinations($controller, ['site:wishlist_template']));

        self::assertSame((new FanaticallyTemplateTranslator())->composeWishlist(self::WISHLIST_PAGE, self::WISHLIST_ITEM)->translatedContent, $this->setting('wishlist_template'));
    }

    /**
     * The wishlist item changed in the saved preview after the page was offered
     * with it in: nothing is imported.
     *
     * @runInSeparateProcess
     */
    public function testAWishlistPartChangedSinceThePreviewImportsNothing(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'fanatically/templates/display/wishlist.php'      => self::WISHLIST_PAGE,
            'fanatically/templates/display/wishlist-item.php' => self::WISHLIST_ITEM,
        ]);
        $form = $this->formForDestinations($controller, ['site:wishlist_template']);

        $path  = $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.entries';
        $lines = file($path);
        self::assertIsArray($lines);
        foreach ($lines as $i => $line) {
            $entry = json_decode($line, true);
            if (($entry['path'] ?? '') === 'fanatically/templates/display/wishlist-item.php') {
                $lines[$i] = json_encode(['content' => '<p>{url}</p>'] + $entry) . "\n";
            }
        }
        file_put_contents($path, implode('', $lines));

        $this->post($controller, $form);

        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertFalse($this->setting('wishlist_template'));
        self::assertStringContainsString('the saved preview is incomplete or damaged', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /**
     * Fanatically's own download ships collective-affiliates.php and
     * collective-codes.php unchanged, so nothing is offered for the collective
     * pages from it. Needs fanatically.zip, like the translator's tests.
     *
     * @runInSeparateProcess
     */
    public function testFanaticallysOwnDownloadOffersNothingForTheCollectivePages(): void
    {
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $controller = $this->makeController();
        $copy       = $this->base . '/fanatically-copy.zip';
        self::assertTrue(copy($zipPath, $copy));
        $this->uploadZip($controller, $copy);

        $page = $this->previewPage($controller);
        self::assertStringNotContainsString('name="pick[site:collective_affiliates_section_template]"', $page);
        self::assertStringNotContainsString('name="pick[site:collective_codes_template]"', $page);
        self::assertStringNotContainsString('name="pick[site:owned_template]"', $page, 'Its owned pages are its defaults too');
        self::assertStringNotContainsString('name="pick[site:past_owned_template]"', $page);
        self::assertStringNotContainsString('name="pick[site:joined_template]"', $page, 'Nor its joined page and wishlist');
        self::assertStringNotContainsString('name="pick[site:wishlist_template]"', $page);
        $defaults = (string) strstr(html_entity_decode($page, ENT_QUOTES), "Fanatically's own defaults");
        self::assertStringContainsString('templates/display/collective-affiliates.php', $defaults);
        self::assertStringContainsString('templates/display/collective-codes.php', $defaults);
    }

    /**
     * A page with one of Luster's blocks tens of thousands of times (inside the
     * reader's size limits) is refused with the reason, through the real upload and
     * preview, inside a modest memory limit. It used to build the translation
     * first, and ran out of memory.
     *
     * @runInSeparateProcess
     */
    public function testManyCopiesOfABlockAreRefusedInsideAModestMemoryLimit(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');

        $this->upload($controller, [
            'templates/display/codes.php'          => str_repeat('{codes_list}', 40_000),
            'templates/display/join.php'           => str_repeat('{form}', 80_000),
            'templates/display/affiliates.php'     => str_repeat('{affiliates}', 40_000),
            'templates/display/affiliate-item.php' => str_repeat('<b>{affiliate_name}</b>', 20_000),
            // {content} is five copies of the item: refused as copies, before any is built.
            'templates/display/owned-listings.php'     => str_repeat('{content}', 50_000),
            'templates/display/owned-listing-item.php' => self::OWNED_ITEM,
            // The joined page and the wishlist: each block once, checked before building.
            'templates/display/joined.php'             => str_repeat('{content_list}', 30_000),
            'templates/display/wishlist.php'           => str_repeat('{content}', 50_000),
            'templates/display/wishlist-item.php'      => self::WISHLIST_ITEM,
        ]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString('Your page has {codes_list} more than once', $page);
        self::assertStringContainsString('Your page has {form} more than once', $page);
        self::assertStringContainsString('Your page has {content} more than once', $page);
        self::assertStringContainsString('Your page has {content_list} more than once', $page);
        self::assertStringContainsString('Translated, this page would be', $page, 'The item alone is too big, so the page is refused before it\'s built');
        self::assertLessThan(128 * 1024 * 1024, memory_get_peak_usage());
    }

    /**
     * One site-wide affiliates file that can't come over, shared by 2,000 folders'
     * pages, goes through the real upload and preview inside a modest memory limit:
     * each folder's row keeps the reason, so the reason names only a few tokens, each
     * cut short. Naming all of them ran out of memory saving the preview.
     *
     * @runInSeparateProcess
     * @dataProvider sharedAffiliatesFilesThatCantComeOver
     */
    public function testASharedAffiliatesFileThatCantComeOverStaysWithinMemory(string $sitePath, string $siteFile, string $folderFile, string $folderText, string $reason): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $zipPath = $this->zipOf(2_001, static fn(int $i): string => $i === 0 ? $sitePath : "fl{$i}/templates/{$folderFile}", static fn(int $i): string => $i === 0 ? $siteFile : $folderText);

        $before   = memory_get_usage();
        $response = $this->uploadZip($controller, $zipPath);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);

        self::assertSame(2_001, substr_count($page, $reason), 'Every folder\'s page, and the site-wide one, says why');
        self::assertStringNotContainsString('class="importable-cb"', $page);
        self::assertLessThan(80 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** @return array<string, array{string, string, string, string, string}> */
    public static function sharedAffiliatesFilesThatCantComeOver(): array
    {
        $tokens = '';
        for ($t = 0; $t < 3_000; $t++) {
            $tokens .= sprintf('{z%04d}', $t);
        }

        return [
            'an item with thousands of unknown tokens' => [
                'fanatically/templates/display/affiliate-item.php', $tokens,
                'affiliates.php', '<section>{affiliates}</section>',
                'uses {z0000}, {z0001}, {z0002}, {z0003}, {z0004} and 2,995 more, which Luster has no match for.',
            ],
            'a page with a very long condition never closed' => [
                'fanatically/templates/display/affiliates.php', '{affiliates}{if_' . str_repeat('x', 60_000) . '}',
                'affiliate-item.php', '<b>{affiliate_name}</b>',
                'Its {if_' . str_repeat('x', 57) . '... block doesn\'t open and close in order',
            ],
        ];
    }

    /**
     * The largest ZIP Luster accepts (the most template files, the most text) goes
     * through the upload and the preview inside a modest memory limit.
     *
     * @runInSeparateProcess
     */
    public function testTheLargestZipLusterAcceptsFitsInAModestMemoryLimit(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');

        $count   = ZipTemplateReader::MAX_TEMPLATE_FILES;
        $body    = str_pad('<p>{title} has {member_count} fans.</p>', intdiv(ZipTemplateReader::MAX_TOTAL_BYTES, $count) - 16);
        $zipPath = $this->base . '/largest.zip';
        $zip     = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        for ($i = 0; $i < $count; $i++) {
            $zip->addFromString("fl{$i}/templates/stats.php", $body);
        }
        $zip->close();
        unset($body);

        $before   = memory_get_usage();
        $response = $this->uploadZip($controller, $zipPath);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = $this->previewPage($controller);

        self::assertStringContainsString('<code class="mono-sm">fl4999/templates/stats.php</code>', $page);
        self::assertLessThan(80 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * Writes a ZIP of $count files straight to disk, so the test itself holds little.
     *
     * @param callable(int): string $name
     * @param callable(int): string $content
     */
    private function zipOf(int $count, callable $name, callable $content): string
    {
        $zipPath = $this->base . '/many.zip';
        $zip     = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        for ($i = 0; $i < $count; $i++) {
            $zip->addFromString($name($i), $content($i));
        }
        $zip->close();

        return $zipPath;
    }

    /**
     * Each file's unrecognised tokens are kept only as the first few and a count,
     * so 5,000 files with 300 each fit (and none of them becomes importable).
     *
     * @runInSeparateProcess
     */
    public function testHundredsOfUnknownTokensInEveryFileStayWithinMemory(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $tokens = '';
        for ($t = 0; $t < 300; $t++) {
            $tokens .= sprintf('{z%03d}', $t);
        }
        $body    = str_pad($tokens, 2080);
        $zipPath = $this->zipOf(ZipTemplateReader::MAX_TEMPLATE_FILES, static fn(int $i): string => "fl{$i}/templates/stats.php", static fn(int $i): string => $body);

        $before = memory_get_usage();
        $this->uploadZip($controller, $zipPath);
        $page = $this->previewPage($controller);

        self::assertStringContainsString('300 unmapped tokens', $page);
        self::assertStringContainsString('and 295 more', $page);
        self::assertStringNotContainsString('class="importable-cb"', $page, 'Unsupported templates stay non-importable');
        self::assertLessThan(80 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * Control characters would grow sixfold when the preview is saved; templates
     * never need them, so a file with them is refused as not plain text.
     *
     * @runInSeparateProcess
     */
    public function testFilesFullOfControlCharactersAreRefusedWithinMemory(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $zipPath = $this->zipOf(ZipTemplateReader::MAX_TEMPLATE_FILES, static fn(int $i): string => "fl{$i}/templates/stats.php", static fn(int $i): string => str_repeat("\x01", 2080));

        $before   = memory_get_usage();
        $response = $this->uploadZip($controller, $zipPath);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = $this->previewPage($controller);

        self::assertStringContainsString('plain text (UTF-8)', $page);
        self::assertStringNotContainsString('class="importable-cb"', $page);
        self::assertLessThan(80 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * Long names full of "&" grow fivefold as HTML. Rows are picked by number,
     * long paths are shortened on the page, and only the first 200 folders get a
     * menu of every listing, so it stays small.
     *
     * @runInSeparateProcess
     */
    public function testLongNamesFullOfAmpersandsStayWithinMemory(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        for ($i = 1; $i <= 50; $i++) {
            $this->addListing('Listing ' . $i . ' & friends', 'https://site.net/fl' . $i . '/');
        }
        $folder  = str_repeat('&', 740);
        $zipPath = $this->zipOf(ZipTemplateReader::MAX_TEMPLATE_FILES, static fn(int $i): string => $folder . $i . '/templates/stats.php', static fn(int $i): string => '<p>{title}</p>');

        $before   = memory_get_usage();
        $response = $this->uploadZip($controller, $zipPath);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = $this->previewPage($controller);

        self::assertSame(ZipTemplateReader::MAX_TEMPLATE_FILES, substr_count($page, 'templates/stats.php</code>'), 'Every file is listed');
        self::assertSame(200, substr_count($page, '<select name="listing['));
        self::assertStringContainsString("the templates in the other 4800 aren't offered", $page);
        self::assertStringContainsString('&amp;&amp;...&amp;&amp;', $page, 'Long paths are shortened in the middle');
        self::assertLessThan(80 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    // -------------------------------------------------------------------------
    // A damaged preview
    // -------------------------------------------------------------------------

    /**
     * Two importable templates going to two places, the saved texts then damaged,
     * both picked: nothing may be saved from an incomplete preview.
     *
     * @return array{0: ImportController, 1: array{pick: array<string, string>, expect: array<string, string>}, 2: string} the controller, the form, the saved texts' path
     */
    private function previewWithTwoOfferedRows(): array
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'templates/display/collective-stats.php' => '<p>{owned_count}</p>',
            'templates/email/join.txt'               => 'Dear {name},',
        ]);
        self::assertSame(2, substr_count($this->previewPage($controller), 'class="importable-cb"'));
        $form = $this->formFor($controller, [0, 1]);

        return [$controller, $form, $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.entries'];
    }

    private function assertNothingImportedFromADamagedPreview(Response $response): void
    {
        self::assertContains('ROLLBACK', $this->pdo->statements);
        $this->assertNothingSaved();
        self::assertFalse($this->email(0, 'join'));
        self::assertStringContainsString('saved preview is incomplete or damaged', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION, 'A damaged preview is thrown away');
    }

    /** @runInSeparateProcess */
    public function testAPreviewMissingAPickedFileImportsNothing(): void
    {
        [$controller, $form, $entries] = $this->previewWithTwoOfferedRows();
        $lines = (string) file_get_contents($entries);
        file_put_contents($entries, substr($lines, 0, (int) strpos($lines, "\n") + 1));

        $this->assertNothingImportedFromADamagedPreview($this->post($controller, $form));
    }

    /** @runInSeparateProcess */
    public function testAPreviewWithAHalfWrittenLineImportsNothing(): void
    {
        [$controller, $form, $entries] = $this->previewWithTwoOfferedRows();
        $lines = (string) file_get_contents($entries);
        file_put_contents($entries, substr($lines, 0, (int) strpos($lines, "\n") + 20));

        $this->assertNothingImportedFromADamagedPreview($this->post($controller, $form));
    }

    /** The form posts row numbers; the apply imports exactly the row picked. @runInSeparateProcess */
    public function testRowsArePickedByTheirNumber(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'templates/email/join.txt'               => 'Dear {name},',
            'templates/display/collective-stats.php' => '<p>{owned_count}</p>',
        ]);

        $response = $this->submit($controller, [$this->rowOf('templates/display/collective-stats.php')]);

        self::assertSame('Imported 1 template: Collective: Stats.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertSame('<p>{owned_active}</p>', $this->setting('collective_stats_template'));
        self::assertSame([], $this->pdo->statementsMatching('/lstr_email_templates/'), 'The join email wasn\'t picked, so nothing touched an email');
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION, 'A finished import\'s preview is cleaned up');

        // History keeps what was there (nothing), under the collective's id, so the
        // collective Templates page's History can bring it back.
        $history = $this->pdo->query('SELECT fanlisting_id, template_key, value FROM lstr_template_revisions')->fetchAll();
        self::assertSame([['fanlisting_id' => TemplateRevisionRepo::COLLECTIVE_ID, 'template_key' => 'collective_stats_template', 'value' => null]], $history);
    }

    /** @runInSeparateProcess */
    public function testAZipLusterCanOnlyReadPartOfIsRefusedWithWhatToZipInstead(): void
    {
        $controller = $this->makeController();
        $response   = $this->upload($controller, [
            'fanatically/templates/display/stats.php' => '<p>a</p>',
            'old-copy/templates/display/stats.php'    => '<p>b</p>',
        ]);

        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertStringContainsString('more than one Fanatically folder', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION);
    }

    /** @runInSeparateProcess */
    public function testAFailureThatIsntADatabaseErrorStillRollsBackAndSaysSo(): void
    {
        $controller = $this->makeController();
        $path       = 'templates/email/join.txt';

        // Importable today, and exactly what the preview showed.
        $this->writePreview($path, 'Dear {name},', [
            'translated_content'  => 'Dear {fan_name},',
            'target_template_key' => 'email:join',
            'importable'          => true,
        ]);
        $form = $this->formFor($controller, [0]);

        // Only PDOException used to be caught: anything else escaped with the
        // transaction still open.
        $this->pdo->beforeStatement = static function (string $sql): void {
            if (str_contains($sql, 'lstr_email_templates')) {
                throw new \RuntimeException('Something unexpected');
            }
        };

        $response = $this->post($controller, $form);
        $this->pdo->beforeStatement = null;

        self::assertFalse($this->pdo->inTransaction(), 'The transaction is never left open');
        self::assertContains('ROLLBACK', $this->pdo->statements);
        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        self::assertStringContainsString('Nothing was imported', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
    }

    // -------------------------------------------------------------------------
    // Listing folders: matched, then saved to their listing
    // -------------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testEachListingFolderGoesToTheListingItsMatchedTo(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/fanlistings/moon/');
        $star       = $this->addListing('Star', 'https://site.net/fanlistings/star/index.php');
        $this->upload($controller, [
            'public_html/fanlistings/moon/templates/stats.php' => '<p>Moon: {title}</p>',
            'public_html/fanlistings/star/templates/stats.php' => '<p>Star: {title}</p>',
        ]);

        // Each folder's menu starts on the listing whose address ends in its name.
        $page = $this->previewPage($controller);
        self::assertStringNotContainsString('class="importable-cb"', $page, 'Nothing imports from a folder before its match is saved');
        self::assertMatchesRegularExpression('~fanlistings/moon</code>.*?<option value="' . $moon . '" selected>Moon</option>~s', $page);
        self::assertMatchesRegularExpression('~fanlistings/star</code>.*?<option value="' . $star . '" selected>Star</option>~s', $page);

        $this->matchFolders($controller, ['public_html/fanlistings/moon' => $moon, 'public_html/fanlistings/star' => $star]);
        self::assertSame('Folder matches saved: 2 of 2 folders will be imported.', $_SESSION['lstr_flash_success'] ?? null);

        $page = $this->previewPage($controller);
        self::assertStringContainsString('Moon: Stats', $page);
        self::assertStringContainsString('Star: Stats', $page);
        self::assertStringNotContainsString('Not matched to a listing', $page);

        $this->submit($controller, [
            $this->rowOf('public_html/fanlistings/moon/templates/stats.php'),
            $this->rowOf('public_html/fanlistings/star/templates/stats.php'),
        ]);

        self::assertSame('Imported 2 templates: Moon: Stats, Star: Stats.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame('<p>Moon: {listing_title}</p>', $this->listingTemplate($moon));
        self::assertSame('<p>Star: {listing_title}</p>', $this->listingTemplate($star));
        // No settings row yet: one INSERT per listing, only while it's in the registry.
        self::assertCount(2, $this->pdo->statementsMatching('/INSERT INTO lstr_fanlisting_settings \(fanlisting_id, stats_template\)\s+SELECT listingid/'));
        $history = $this->pdo->query('SELECT fanlisting_id, template_key FROM lstr_template_revisions ORDER BY fanlisting_id')->fetchAll();
        self::assertSame([['fanlisting_id' => $moon, 'template_key' => 'stats_template'], ['fanlisting_id' => $star, 'template_key' => 'stats_template']], $history);
    }

    /** @runInSeparateProcess */
    public function testAFolderSetToDontImportBringsNothingOver(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, ['moon/templates/stats.php' => '<p>{title}</p>']);

        $this->matchFolders($controller, ['moon' => 0]);
        $page = $this->previewPage($controller);

        self::assertStringNotContainsString('class="importable-cb"', $page);
        self::assertStringContainsString('Not matched to a listing', $page);
        self::assertMatchesRegularExpression('~<option value="0">Don\'t import</option>\s*<option value="' . $moon . '">Moon</option>~', $page, 'The saved choice is kept, not the suggestion');

        // Posting the listing anyway is refused: it isn't on the preview.
        $this->post($controller, ['pick' => ['listing:' . $moon . ':stats_template' => '0'], 'expect' => ['listing:' . $moon . ':stats_template' => str_repeat('0', 64)]]);
        $this->assertNothingSaved();
    }

    /**
     * Each folder's menu lists every listing, so 200 folders and 1,000 listings with
     * long names made tens of MB of menus. Past a limit, the listings are listed once
     * and each folder gets a box instead.
     *
     * @runInSeparateProcess
     */
    public function testManyFoldersAndManyListingsStayWithinMemory(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $this->pdo->beginTransaction();
        for ($i = 1; $i <= 1000; $i++) {
            $this->addListing(str_pad('Listing ' . $i . ' & friends ', 150, 'x'), 'https://site.net/l' . $i . '/');
        }
        $this->pdo->commit();
        $zipPath = $this->zipOf(200, static fn(int $i): string => "f{$i}/templates/stats.php", static fn(int $i): string => '<p>{title}</p>');

        $before = memory_get_usage();
        $this->uploadZip($controller, $zipPath);
        $page = $this->previewPage($controller);

        self::assertStringContainsString('<datalist id="tpl-rescue-listings">', $page);
        self::assertStringNotContainsString('<select name="listing[', $page);
        self::assertSame(200, substr_count($page, 'list="tpl-rescue-listings"'));
        self::assertSame(1000, substr_count($page, '<option value="'), 'Each listing is listed once');
        self::assertLessThan(2 * 1024 * 1024, strlen($page));
        self::assertLessThan(40 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * In a box, a choice from the list ("Name (#12)") or a name only one listing has
     * picks that listing, and an empty box doesn't import the folder. A name no
     * listing has, or two do, saves nothing and says which folders.
     *
     * @runInSeparateProcess
     */
    public function testAFolderBoxTakesAChoiceOrAUniqueNameAndRefusesTheRest(): void
    {
        $controller = $this->makeController();
        $ids        = [];
        for ($i = 1; $i <= 100; $i++) {
            $ids[$i] = $this->addListing(str_pad('Listing ' . $i . ' ', 250, 'x'), 'https://site.net/l' . $i . '/');
        }
        $twin = str_pad('Twin ', 250, 'y');
        $this->addListing($twin, 'https://site.net/twin-a/');
        $this->addListing($twin, 'https://site.net/twin-b/');
        $files = [];
        for ($i = 0; $i < 40; $i++) {
            $files["f{$i}/templates/stats.php"] = '<p>' . $i . ' {title}</p>';
        }
        $this->upload($controller, $files);
        self::assertStringContainsString('each folder has a box instead of a menu', $this->previewPage($controller));

        $name = static fn(int $i): string => str_pad('Listing ' . $i . ' ', 250, 'x');
        $post = ['listing_name' => array_fill(0, 40, '')];
        $post['listing_name'][0] = $name(1) . ' (#' . $ids[1] . ')';
        $post['listing_name'][1] = '  ' . strtoupper($name(2)) . ' ';
        $post['listing_name'][2] = 'Nobody at all';
        $post['listing_name'][3] = $twin;
        $controller->templateFolders(new Request([], $post, ['REQUEST_METHOD' => 'POST'], [], []), []);

        $message = (string) ($_SESSION['lstr_flash_error'] ?? '');
        self::assertStringContainsString('Nothing was saved', $message);
        self::assertStringContainsString('f2, f3.', $message);
        self::assertArrayNotHasKey('mapping', $this->meta());

        $post['listing_name'][2] = '';
        $post['listing_name'][3] = '';
        $controller->templateFolders(new Request([], $post, ['REQUEST_METHOD' => 'POST'], [], []), []);

        self::assertSame('Folder matches saved: 2 of 40 folders will be imported.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame([$ids[1], $ids[2]], array_slice($this->meta()['mapping'], 0, 2));
        $page = $this->previewPage($controller);
        self::assertStringContainsString('value="' . $name(1) . ' (#' . $ids[1] . ')" list="tpl-rescue-listings"', $page, 'The saved choice is shown in its box');
        self::assertStringContainsString('<strong>' . $name(2) . ': Stats</strong>', $page);
    }

    /**
     * A box holds a name, never a listing number: a listing called "24" is found by
     * that name, not mistaken for listing #24, all the way to where its template is
     * saved. A menu only sends numbers.
     *
     * @runInSeparateProcess
     */
    public function testABoxWithANumberForANameMeansThatName(): void
    {
        $controller = $this->makeController();
        $named24    = $this->addListing('24', 'https://site.net/a/');
        for ($i = 2; $i <= 24; $i++) {
            $last = $this->addListing('Listing ' . $i, 'https://site.net/l' . $i . '/');
        }
        self::assertSame([1, 24], [$named24, $last]);
        $this->upload($controller, ['zz/templates/stats.php' => '<p>{title}</p>']);
        $folders = static fn(array $post): Request => new Request([], $post, ['REQUEST_METHOD' => 'POST'], [], []);
        $saved   = fn(): ?array => $this->meta()['mapping'] ?? null;

        // A menu's 24 is listing #24.
        $controller->templateFolders($folders(['listing' => ['24']]), []);
        self::assertSame([24], $saved());

        // A box's 24 is the listing called 24, and so is its choice from the list.
        $controller->templateFolders($folders(['listing_name' => ['24']]), []);
        self::assertSame([1], $saved());
        $controller->templateFolders($folders(['listing_name' => ['Listing 24 (#24)']]), []);
        self::assertSame([24], $saved());
        $controller->templateFolders($folders(['listing_name' => ['24 (#1)']]), []);
        self::assertSame([1], $saved());

        // A number that's only another listing's id names nothing.
        $controller->templateFolders($folders(['listing_name' => ['2']]), []);
        self::assertStringContainsString('couldn\'t tell which listing you meant for zz', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame([1], $saved(), 'Nothing was saved');

        // All the way through: the Stats goes to the listing called 24.
        $page = $this->previewPage($controller);
        self::assertStringContainsString('<strong>24: Stats</strong>', $page);
        $this->submit($controller, [$this->rowOf('zz/templates/stats.php')]);
        self::assertSame('<p>{listing_title}</p>', $this->listingTemplate($named24));
        self::assertFalse($this->listingTemplate(24), 'Listing #24 is left alone');

        // A listing actually named like another's choice makes that text name two listings.
        $this->pdo->exec("UPDATE owned SET subject = '24 (#1)', title = '24 (#1)' WHERE listingid = 2");
        $this->upload($controller, ['zz/templates/stats.php' => '<p>{title}</p>']);
        $controller->templateFolders($folders(['listing_name' => ['24 (#1)']]), []);
        self::assertStringContainsString('couldn\'t tell which listing you meant', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertNull($saved());

        // A form with both, or neither, for a folder isn't this page's form.
        $controller->templateFolders($folders(['listing' => ['1'], 'listing_name' => ['24']]), []);
        self::assertNull($saved());
        $controller->templateFolders($folders([]), []);
        self::assertNull($saved());
    }

    /**
     * The suggestion is only a starting point: the longest match on the end of a
     * listing's address wins, a tie suggests nothing, and a listing at the top of
     * its site never matches.
     *
     * @runInSeparateProcess
     */
    public function testTheFolderSuggestionTakesTheLongestUniqueMatch(): void
    {
        $controller = $this->makeController();
        $long       = $this->addListing('Moon (fanlistings)', 'https://site.net/fanlistings/moon/');
        $this->addListing('Moon (top)', 'https://site.net/moon/');
        $this->addListing('Home', 'https://site.net/');
        $this->addListing('Sun one', 'https://one.net/sun/');
        $this->addListing('Sun two', 'https://two.net/sun/');
        $listings = (new ListingRepo($this->app->getDatabase(), $this->app->getConfig()))->getAll();

        $suggest = new \ReflectionMethod(ImportController::class, 'tplRescueSuggest');
        $suggest->setAccessible(true);

        self::assertSame($long, $suggest->invoke($controller, 'public_html/fanlistings/moon', $listings));
        self::assertSame(0, $suggest->invoke($controller, 'sun', $listings), 'Two listings end in sun/');
        self::assertSame(0, $suggest->invoke($controller, 'nothing-like-it', $listings));
        self::assertSame(0, $suggest->invoke($controller, '', $listings));
    }

    /** @runInSeparateProcess */
    public function testTwoFoldersMatchedToOneListingMakeTheOwnerPickOne(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'moon/templates/stats.php'     => '<p>New: {title}</p>',
            'old-moon/templates/stats.php' => '<p>Old: {title}</p>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon, 'old-moon' => $moon]);

        // One place, two files: a choice, with "Don't import" picked to begin with.
        $page = $this->previewPage($controller);
        self::assertSame(1, substr_count($page, '<strong>Moon: Stats</strong>'));
        self::assertSame(2, preg_match_all('~type="radio" name="pick\[listing:' . $moon . ':stats_template\]" value="\d+"~', $page));
        self::assertMatchesRegularExpression('~name="pick\[listing:' . $moon . ':stats_template\]" value="" checked> Don\'t import~', $page);

        $this->submit($controller, [$this->rowOf('old-moon/templates/stats.php')]);

        self::assertSame('<p>Old: {listing_title}</p>', $this->listingTemplate($moon));
    }

    /** @runInSeparateProcess */
    public function testAListingDeletedSinceThePreviewImportsNothing(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'moon/templates/stats.php'               => '<p>{title}</p>',
            'templates/display/collective-stats.php' => '<p>{owned_count}</p>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);
        $form = $this->formFor($controller, [$this->rowOf('moon/templates/stats.php'), $this->rowOf('templates/display/collective-stats.php')]);

        $this->pdo->quiet("DELETE FROM owned WHERE listingid = {$moon}");
        $response = $this->post($controller, $form);

        $this->assertNothingSaved();
        self::assertStringContainsString('something changed since the preview: Listing #' . $moon . ': Stats (the listing was deleted)', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        self::assertArrayHasKey('lstr_tpl_rescue_handle', $_SESSION, 'The preview stays, to look again');
    }

    /**
     * A listing's templates share one settings row, so two of them into a listing
     * with no row yet must be one INSERT holding both (two would collide). Only
     * Stats translates from a listing folder until the item and form rules come,
     * so this runs the save step itself.
     *
     * @runInSeparateProcess
     */
    public function testTwoTemplatesIntoOneListingWithNoSettingsRowAreOneInsert(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $nothing    = hash('sha256', 'nothing saved');
        $dest       = static fn(string $column): array => [
            'id' => 'listing:' . $moon . ':' . $column, 'type' => 'listing', 'key' => $column, 'scope' => $moon, 'candidates' => [0],
        ];
        $destinations = ['listing:' . $moon . ':stats_template' => $dest('stats_template'), 'listing:' . $moon . ':codes_template' => $dest('codes_template')];

        $save = new \ReflectionMethod(ImportController::class, 'tplRescueSave');
        $save->setAccessible(true);
        $db = $this->app->getDatabase();
        $db->beginTransaction();
        $saved = $save->invoke(
            $controller,
            $db,
            new ListingRepo($db, $this->app->getConfig()),
            $destinations,
            ['listing:' . $moon . ':stats_template' => '<p>stats</p>', 'listing:' . $moon . ':codes_template' => '{each_code}{/each_code}'],
            ['listing:' . $moon . ':stats_template' => $nothing, 'listing:' . $moon . ':codes_template' => $nothing],
            1,
            [$moon => 'Moon'],
        );
        $db->commit();

        self::assertSame(['refused' => [], 'pinned' => []], $saved);
        self::assertCount(1, $this->pdo->statementsMatching('/INSERT INTO lstr_fanlisting_settings/'));
        self::assertSame('<p>stats</p>', $this->listingTemplate($moon));
        self::assertSame('{each_code}{/each_code}', $this->listingTemplate($moon, 'codes_template'));
    }

    // -------------------------------------------------------------------------
    // Site-wide templates and emails
    // -------------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testASiteWideStatsBecomesTheGlobalTemplate(): void
    {
        $controller = $this->makeController();
        $this->addListing('Moon', 'https://site.net/moon/');
        $this->pdo->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES (1, '<p>mine</p>')");
        $this->upload($controller, ['templates/display/stats.php' => '<p>{title}</p>']);

        $page = $this->previewPage($controller);
        self::assertStringContainsString('<strong>Global Templates: Stats</strong>', $page);
        self::assertStringContainsString('1 listing has its own Stats template, which still wins there.', $page);

        $this->submit($controller, [0]);

        self::assertSame('Imported 1 template: Global Templates: Stats.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame('<p>{listing_title}</p>', $this->setting('listing_default_stats_template'));
        self::assertSame('<p>mine</p>', $this->listingTemplate(1), 'A listing\'s own template is left alone');
        $history = $this->pdo->query('SELECT fanlisting_id, template_key, value FROM lstr_template_revisions')->fetchAll();
        self::assertSame([['fanlisting_id' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'template_key' => 'listing_default_stats_template', 'value' => null]], $history, 'Global Templates History can bring it back');
    }

    // -------------------------------------------------------------------------
    // A Global Template, and the listings it shouldn't reach (pins)
    // -------------------------------------------------------------------------

    /**
     * A whole site where the site-wide Stats is customised and each listing folder
     * holds something different. Returns each listing's number.
     *
     * - Moon's folder: Fanatically's standard Stats (pinned to Luster's standard one)
     * - Star's folder: a Stats that can't come over (pinned to its current look)
     * - Sun's folder: the same as the site-wide one
     * - Sky's folder: its own Stats, which translates
     * - Own's folder: Fanatically's standard Stats, but Own has a Luster template of its own
     * - Plain: no folder (shows the Global Template, as it showed the site-wide one)
     *
     * @return array<string, int>
     */
    private function siteWithPins(ImportController $controller, ?string $currentGlobal): array
    {
        $ids = [];
        foreach (['Moon', 'Star', 'Sun', 'Sky', 'Own', 'Plain'] as $name) {
            $ids[$name] = $this->addListing($name, 'https://site.net/' . strtolower($name) . '/');
        }
        $this->pdo->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES ({$ids['Own']}, '<p>mine</p>')");
        if ($currentGlobal !== null) {
            $this->pdo->prepare("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('listing_default_stats_template', ?)")->execute([$currentGlobal]);
        }

        $stock = '<p>Stock {title}</p>';
        $this->upload($controller, [
            'fanatically/admin/default-templates/display/stats.php' => $stock,
            'fanatically/templates/display/stats.php'               => '<p>Site: {title}</p>',
            'moon/templates/stats.php'                               => $stock,
            'star/templates/stats.php'                               => '<p>{title} {not_a_fanatically_token}</p>',
            'sun/templates/stats.php'                                => '<p>Site: {title}</p>',
            'sky/templates/stats.php'                                => '<p>Sky: {title}</p>',
            'own/templates/stats.php'                                => $stock,
        ]);
        $this->matchFolders($controller, ['moon' => $ids['Moon'], 'star' => $ids['Star'], 'sun' => $ids['Sun'], 'sky' => $ids['Sky'], 'own' => $ids['Own']]);

        return $ids;
    }

    /** @runInSeparateProcess */
    public function testAGlobalTemplateKeepsListingsWithTheirOwnFanaticallyVersionLookingTheSame(): void
    {
        $controller = $this->makeController();
        $ids        = $this->siteWithPins($controller, '<p>old global</p>');

        $page = $this->previewPage($controller);
        self::assertStringContainsString("Won't reach Moon: its folder had Fanatically's standard Stats, so Moon gets Luster's standard Stats as its own.", html_entity_decode($page, ENT_QUOTES));
        self::assertStringContainsString("Won't reach Star: its folder's Stats can't come over, so Star keeps the Stats it shows now.", html_entity_decode($page, ENT_QUOTES));
        self::assertStringNotContainsString("Won't reach Own", html_entity_decode($page, ENT_QUOTES), 'Its own Luster template wins anyway');
        self::assertStringNotContainsString('looks a little different from the built-in version', $page, 'Stats looks the same either way');
        self::assertStringContainsString('name="expect[listing:' . $ids['Moon'] . ':stats_template]"', $page);
        self::assertStringContainsString('name="expect[listing:' . $ids['Star'] . ':stats_template]"', $page);
        self::assertStringContainsString('Comes out the same as the site-wide one.', $page);
        self::assertStringContainsString('Not ticking this means Sky uses the site-wide Stats, if you import that.', $page);

        $this->submit($controller, [$this->rowOf('fanatically/templates/display/stats.php'), $this->rowOf('sun/templates/stats.php')]);

        self::assertSame(
            'Imported 2 templates: Global Templates: Stats, Sun: Stats. Kept Moon: Stats, Star: Stats looking the way they did, with a template of their own.',
            $_SESSION['lstr_flash_success'] ?? null,
        );
        self::assertSame('<p>Site: {listing_title}</p>', $this->setting('listing_default_stats_template'));
        self::assertSame(TemplateRescueScope::standardText('stats_template'), $this->listingTemplate($ids['Moon']));
        self::assertSame('<p>old global</p>', $this->listingTemplate($ids['Star']), 'Star keeps what it showed until now');
        self::assertFalse($this->listingTemplate($ids['Sun']), 'Sun already shows the same through the Global Template');
        self::assertFalse($this->listingTemplate($ids['Sky']), 'Sky\'s row wasn\'t ticked');
        self::assertSame('<p>mine</p>', $this->listingTemplate($ids['Own']));
        self::assertFalse($this->listingTemplate($ids['Plain']));

        $history = $this->pdo->query('SELECT fanlisting_id, template_key, value FROM lstr_template_revisions ORDER BY fanlisting_id')->fetchAll();
        self::assertSame([
            ['fanlisting_id' => $ids['Moon'], 'template_key' => 'stats_template', 'value' => null],
            ['fanlisting_id' => $ids['Star'], 'template_key' => 'stats_template', 'value' => null],
            ['fanlisting_id' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'template_key' => 'listing_default_stats_template', 'value' => '<p>old global</p>'],
        ], $history, 'Every pin can be undone from History');
    }

    /**
     * With no Global Template saved before, a listing that can't bring its own over
     * was showing Luster's standard Stats, so that's what it keeps. A row the same
     * as the site-wide one is saved where the listing has a template of its own.
     *
     * @runInSeparateProcess
     */
    public function testWithNoGlobalTemplateBeforeAPinKeepsTheStandardLook(): void
    {
        $controller = $this->makeController();
        $ids        = $this->siteWithPins($controller, null);
        $this->pdo->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES ({$ids['Sun']}, '<p>sun own</p>')");

        $this->submit($controller, [$this->rowOf('fanatically/templates/display/stats.php'), $this->rowOf('sun/templates/stats.php')]);

        self::assertSame(TemplateRescueScope::standardText('stats_template'), $this->listingTemplate($ids['Star']));
        self::assertSame('<p>Site: {listing_title}</p>', $this->listingTemplate($ids['Sun']), 'Sun had its own, so the import replaces it');
    }

    /** @runInSeparateProcess */
    public function testNothingIsPinnedWhenTheGlobalTemplateIsntImported(): void
    {
        $controller = $this->makeController();
        $ids        = $this->siteWithPins($controller, '<p>old global</p>');

        $this->submit($controller, [$this->rowOf('sky/templates/stats.php'), $this->rowOf('sun/templates/stats.php')]);

        self::assertSame('Imported 2 templates: Sun: Stats, Sky: Stats.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame('<p>old global</p>', $this->setting('listing_default_stats_template'));
        self::assertFalse($this->listingTemplate($ids['Moon']));
        self::assertFalse($this->listingTemplate($ids['Star']));
        self::assertSame('<p>Site: {listing_title}</p>', $this->listingTemplate($ids['Sun']), 'Without the Global Template, Sun\'s row is its own');
    }

    /** @runInSeparateProcess */
    public function testAPinnedListingChangedSinceThePreviewImportsNothing(): void
    {
        $controller = $this->makeController();
        $ids        = $this->siteWithPins($controller, '<p>old global</p>');
        $form       = $this->formFor($controller, [$this->rowOf('fanatically/templates/display/stats.php')]);

        // Moon gets a template of its own, and Own loses its, after the preview.
        $this->pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES ({$ids['Moon']}, '<p>moon now</p>')");
        $this->pdo->quiet("UPDATE lstr_fanlisting_settings SET stats_template = NULL WHERE fanlisting_id = {$ids['Own']}");
        $this->post($controller, $form);

        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertSame('<p>old global</p>', $this->setting('listing_default_stats_template'));
        self::assertFalse($this->listingTemplate($ids['Star']));
        $message = (string) ($_SESSION['lstr_flash_error'] ?? '');
        self::assertStringContainsString('Moon: Stats', $message);
        self::assertStringContainsString('Own: Stats', $message);
    }

    /** A listing file Luster couldn't read can't come over either. @runInSeparateProcess */
    public function testAnUnreadableListingFileIsPinnedToItsCurrentLook(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('listing_default_stats_template', '<p>old global</p>')");
        $this->upload($controller, [
            'templates/display/stats.php' => '<p>Site: {title}</p>',
            'moon/templates/stats.php'    => "<p>\x01</p>",
        ]);
        self::assertStringContainsString('plain text (UTF-8)', $this->previewPage($controller));
        $this->matchFolders($controller, ['moon' => $moon]);

        $this->submit($controller, [$this->rowOf('templates/display/stats.php')]);

        self::assertSame('<p>old global</p>', $this->listingTemplate($moon));
    }

    /**
     * Where saving Luster's standard text looks different from the built-in page,
     * the pin says so before it's saved. Only Stats imports from Fanatically until
     * the form rules come, so this asks the preview step itself, about Join.
     *
     * @runInSeparateProcess
     */
    public function testAPinThatLooksALittleDifferentSaysSo(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $current    = new \ReflectionMethod(ImportController::class, 'tplRescueCurrent');
        $current->setAccessible(true);
        $dest = ['site:listing_default_join_form_template' => [
            'id' => 'site:listing_default_join_form_template', 'type' => 'site', 'key' => 'listing_default_join_form_template',
            'scope' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'candidates' => [0],
        ]];
        $pins = ['join_form_template' => [$moon => ['kind' => TemplateRescueScope::STOCK, 'paths' => ['moon/templates/join.php']]]];

        $found = $current->invoke($controller, $this->app->getDatabase(), $dest, [$moon => 'Moon'], $pins);

        self::assertSame('listing:' . $moon . ':join_form_template', $found['site:listing_default_join_form_template']['pins'][0]['expect_id']);
        self::assertStringContainsString("Moon's Join Form will be Luster's standard one saved as its own template, which looks a little different", $found['site:listing_default_join_form_template']['pins'][0]['note']);
        self::assertNotContains('join_form_template', TemplateRescueScope::PIN_RENDERS_THE_SAME);
    }

    /**
     * Until the folder matches are saved, Luster can't tell which listings a Global
     * Template shouldn't reach, so it isn't offered, and a form posting it anyway is
     * refused. Before, it imported, and Moon took it without a pin.
     *
     * @runInSeparateProcess
     */
    public function testAGlobalTemplateWaitsUntilTheFolderMatchesAreSaved(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $stock      = '<p>Stock {title}</p>';
        $this->upload($controller, [
            'fanatically/admin/default-templates/display/stats.php' => $stock,
            'fanatically/templates/display/stats.php'               => '<p>Site: {title}</p>',
            'fanatically/templates/display/collective-stats.php'    => '<p>{owned_count}</p>',
            'moon/templates/stats.php'                               => $stock,
        ]);
        $global = 'site:listing_default_stats_template';

        $page = $this->previewPage($controller);
        self::assertStringNotContainsString('name="pick[' . $global . ']"', $page);
        self::assertStringContainsString('Save the folder matches first: 1 of your fanlisting folders has its own Stats', html_entity_decode($page, ENT_QUOTES));
        self::assertStringContainsString('name="pick[site:collective_stats_template]"', $page, 'A template no folder has its own version of doesn\'t wait');

        // Posted anyway, with what the page would have sent for it.
        $this->post($controller, [
            'pick'   => [$global => (string) $this->rowOf('fanatically/templates/display/stats.php')],
            'expect' => [$global => hash('sha256', 'nothing saved')],
            'scope'  => $this->scopeOf($page),
        ]);
        $this->assertNothingSaved();
        self::assertStringContainsString("Nothing was imported, because Global Templates: Stats can't be saved yet. Save the folder matches first", (string) ($_SESSION['lstr_flash_error'] ?? ''));

        // Once Moon's folder is matched, it's offered, and saved with Moon's pin.
        $this->matchFolders($controller, ['moon' => $moon]);
        $this->submit($controller, [$this->rowOf('fanatically/templates/display/stats.php')]);
        self::assertSame('<p>Site: {listing_title}</p>', $this->setting('listing_default_stats_template'));
        self::assertSame(TemplateRescueScope::standardText('stats_template'), $this->listingTemplate($moon));
    }

    /**
     * Luster matches up to 200 folders from one ZIP. A folder past that with its own
     * Stats can never be matched, so Luster could never keep its listing's look: the
     * Global Stats can't come from this ZIP, even with the other 200 matched.
     *
     * @runInSeparateProcess
     */
    public function testAGlobalTemplateWithAFolderPastTheLimitCantBeImported(): void
    {
        $controller = $this->makeController();
        $stock      = '<p>Stock {title}</p>';
        $files      = [
            'fanatically/admin/default-templates/display/stats.php' => $stock,
            'fanatically/templates/display/stats.php'               => '<p>Site: {title}</p>',
        ];
        $ids = [];
        $this->pdo->beginTransaction();
        for ($i = 1; $i <= 201; $i++) {
            $ids[]                                   = $this->addListing('Listing ' . $i, 'https://site.net/f' . $i . '/');
            $files['f' . $i . '/templates/stats.php'] = $stock;
        }
        $this->pdo->commit();
        $this->upload($controller, $files);

        // Every folder on the page matched to a listing of its own.
        $controller->templateFolders(new Request([], ['listing' => array_map('strval', array_slice($ids, 0, 200))], ['REQUEST_METHOD' => 'POST'], [], []), []);
        self::assertSame('Folder matches saved: 200 of 200 folders will be imported.', $_SESSION['lstr_flash_success'] ?? null);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringNotContainsString('name="pick[site:listing_default_stats_template]"', $page);
        self::assertStringContainsString('1 of your fanlisting folders with its own Stats is past the 200 Luster can match from one ZIP', $page);
        self::assertStringNotContainsString("Won't reach", $page, 'No pins are shown for a Global Template that can\'t be saved');

        $this->post($controller, [
            'pick'   => ['site:listing_default_stats_template' => (string) $this->rowOf('fanatically/templates/display/stats.php')],
            'expect' => ['site:listing_default_stats_template' => hash('sha256', 'nothing saved')],
            'scope'  => $this->scopeOf($page),
        ]);
        $this->assertNothingSaved();
        self::assertStringContainsString('is past the 200 Luster can match', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /**
     * "Don't import" is the owner's answer for a folder: its listing gets no pin, so
     * the Global Template's row says it'll reach whichever listing that folder is.
     *
     * @runInSeparateProcess
     */
    public function testAFolderSetToDontImportIsNamedOnTheGlobalTemplate(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $stock      = '<p>Stock {title}</p>';
        $this->upload($controller, [
            'fanatically/admin/default-templates/display/stats.php' => $stock,
            'fanatically/templates/display/stats.php'               => '<p>Site: {title}</p>',
            'moon/templates/stats.php'                               => $stock,
        ]);
        $this->matchFolders($controller, ['moon' => 0]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString('The folder moon is set to "Don\'t import" but has its own Stats, so if it belongs to one of your listings, that listing will show this one.', $page);
        self::assertStringNotContainsString("Won't reach", $page);

        $this->submit($controller, [$this->rowOf('fanatically/templates/display/stats.php')]);
        self::assertSame('Imported 1 template: Global Templates: Stats.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertFalse($this->listingTemplate($moon), 'No pin: the owner said not to import that folder');
    }

    /**
     * The import form is tied to the folder matches it was drawn from. Here, the
     * preview says the Global Stats won't reach Moon; another tab moves Moon's
     * folder to Star, which has its own Stats; the first form mustn't save the Global
     * Stats without Moon's pin. Saving the same matches again changes nothing the
     * form promised, so then it still works.
     *
     * @runInSeparateProcess
     */
    public function testAFormDrawnBeforeTheFolderMatchesChangedImportsNothing(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $star       = $this->addListing('Star', 'https://site.net/star/');
        $this->pdo->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES ({$star}, '<p>star own</p>')");
        $stock = '<p>Stock {title}</p>';
        $this->upload($controller, [
            'fanatically/admin/default-templates/display/stats.php' => $stock,
            'fanatically/templates/display/stats.php'               => '<p>Site: {title}</p>',
            'moon/templates/stats.php'                               => $stock,
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);
        self::assertStringContainsString("Won't reach Moon", html_entity_decode($this->previewPage($controller), ENT_QUOTES));
        $form = $this->formFor($controller, [$this->rowOf('fanatically/templates/display/stats.php')]);

        // Another tab: Moon's folder is Star's after all.
        $this->matchFolders($controller, ['moon' => $star]);
        $this->post($controller, $form);

        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertFalse($this->setting('listing_default_stats_template'));
        self::assertFalse($this->listingTemplate($moon));
        self::assertSame('<p>star own</p>', $this->listingTemplate($star));
        self::assertStringContainsString('the folder matches changed (or another ZIP was uploaded) after this page was shown', (string) ($_SESSION['lstr_flash_error'] ?? ''));

        // Back to Moon: the matches the form was drawn from, so what it said holds.
        $this->matchFolders($controller, ['moon' => $moon]);
        $this->post($controller, $form);
        self::assertSame('<p>Site: {listing_title}</p>', $this->setting('listing_default_stats_template'));
        self::assertSame(TemplateRescueScope::standardText('stats_template'), $this->listingTemplate($moon));
    }

    /**
     * A form drawn from an earlier upload imports nothing, even when the new ZIP is
     * the same one. A form that doesn't say what it was drawn from is refused too.
     *
     * @runInSeparateProcess
     */
    public function testAFormFromAnEarlierUploadImportsNothing(): void
    {
        $controller = $this->makeController();
        $files      = ['templates/display/collective-stats.php' => '<p>{owned_count}</p>'];
        $this->upload($controller, $files);
        $old = $this->formFor($controller, [0]);

        $this->upload($controller, $files);
        $this->post($controller, $old);
        $this->assertNothingSaved();
        self::assertStringContainsString('or another ZIP was uploaded', (string) ($_SESSION['lstr_flash_error'] ?? ''));

        $form = $this->formFor($controller, [0]);
        unset($form['scope']);
        $this->post($controller, $form);
        $this->assertNothingSaved();

        $this->submit($controller, [0]);
        self::assertSame('<p>{owned_active}</p>', $this->setting('collective_stats_template'));
    }

    /** @runInSeparateProcess */
    public function testASiteWideEmailBecomesTheGlobalEmailAndCanBeUndone(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        // Moon has its own Join email, which still wins there.
        $this->pdo->prepare("INSERT INTO lstr_email_templates (fanlisting_id, type, subject, body) VALUES (:id, 'join', 'Moon joined', 'Moon body')")->execute(['id' => $moon]);
        $this->upload($controller, ['templates/email/join.txt' => 'Dear {name},']);

        $page = $this->previewPage($controller);
        self::assertStringContainsString('Global email: Join Confirmation', $page);
        self::assertStringContainsString('1 listing has its own Join Confirmation email, which still wins there.', $page);

        $this->submit($controller, [0]);

        self::assertSame('Imported 1 template: Global email: Join Confirmation.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame(['enabled' => 1, 'subject' => EmailTemplateRepo::defaultSubject('join'), 'body' => 'Dear {fan_name},'], $this->email(0, 'join'));
        self::assertSame(['enabled' => 1, 'subject' => 'Moon joined', 'body' => 'Moon body'], $this->email($moon, 'join'), 'A listing\'s own email is left alone');

        // The Emails page's undo takes it back to nothing.
        $undo = (new EmailTemplateChanges($this->app->getDatabase()))->undoable();
        self::assertCount(1, $undo);
        self::assertSame(EmailTemplateChanges::DONE, (new EmailTemplateChanges($this->app->getDatabase()))->undo($undo[0]['id']));
        self::assertFalse($this->email(0, 'join'));
    }

    /**
     * A row with a blank subject is passed over when an email is sent, so the
     * imported words would never be used. It gets the built-in subject; a subject
     * the owner wrote is kept.
     *
     * @runInSeparateProcess
     */
    public function testAnEmailWithABlankSubjectGetsTheBuiltInOneAndAWrittenOneIsKept(): void
    {
        $controller = $this->makeController();
        $this->pdo->exec("INSERT INTO lstr_email_templates (fanlisting_id, type, enabled, subject, body) VALUES (0, 'join', 0, '', 'Old join')");
        $this->pdo->exec("INSERT INTO lstr_email_templates (fanlisting_id, type, subject, body) VALUES (0, 'update', 'Updated at our place', 'Old update')");
        $this->upload($controller, [
            'templates/email/join.txt'   => 'Dear {name},',
            'templates/email/update.txt' => 'Updated, {name}',
        ]);

        $page = $this->previewPage($controller);
        self::assertStringContainsString('This email is turned off in Luster. Importing changes its words and leaves it off.', $page);
        self::assertStringContainsString('the Emails page can undo it', $page);

        $this->submit($controller, [$this->rowOf('templates/email/join.txt'), $this->rowOf('templates/email/update.txt')]);

        self::assertSame(['enabled' => 0, 'subject' => EmailTemplateRepo::defaultSubject('join'), 'body' => 'Dear {fan_name},'], $this->email(0, 'join'));
        self::assertSame(['enabled' => 1, 'subject' => 'Updated at our place', 'body' => 'Updated, {fan_name}'], $this->email(0, 'update'));
    }

    /** Fanatically's emails it sent for a fanlisting and for the collective alike (C28). */
    private const BOTH_PLACES_EMAILS = [
        'templates/email/admin-new-affiliate.txt'     => "Apply: {subject} for {listing_title}\nReview: {admin_url}",
        'templates/email/affiliate-approved.txt'      => "You're in, {subject}!\n{owner_name}",
        'templates/email/admin-new-code-donation.txt' => "Code for {listing_title} from {donor_name}\nReview: {admin_url}",
        'templates/email/donor-code-approved.txt'     => "Thanks, {donor_name}!\n{owner_name}",
    ];

    /** Each file's Luster email, and what it becomes. */
    private const BOTH_PLACES_TRANSLATED = [
        'affiliate_applied'  => "Apply: {aff_name} for {listing_title}\nReview: {admin_url}",
        'affiliate_approved' => "You're in, {aff_name}!\n{owner_name}",
        'notify_code'        => "Code for {listing_title} from {fan_name}\nReview: {admin_url}",
    ];

    /**
     * Each of these is offered for Luster's global email and its collective one, and
     * each is saved only where it's ticked. Fanatically never sent its code approval
     * for a collective code, so that one is offered for the global email only.
     *
     * @dataProvider emailPlaces
     * @param list<string> $picked
     * @runInSeparateProcess
     */
    public function testAnEmailFanaticallySentForBothIsOfferedForBothPlaces(array $picked): void
    {
        $controller = $this->makeController();
        $this->upload($controller, self::BOTH_PLACES_EMAILS);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertSame(3, substr_count($page, "Fanatically used the same file for the collective, so it's offered for Luster's collective email too, to tick on its own."));
        self::assertSame(1, substr_count($page, "For a code donated to the collective, Fanatically left {listing_title} blank. Luster fills it with your website's name."));
        self::assertStringContainsString('Fanatically never sent this for codes donated to the collective', $page);
        self::assertStringNotContainsString('pick[email:-1:code_approved]', $page);

        $this->post($controller, $this->formForDestinations($controller, $picked));

        foreach (self::BOTH_PLACES_TRANSLATED as $type => $body) {
            foreach ([0 => EmailTemplateRepo::defaultSubject($type), -1 => EmailTemplateRepo::collectiveDefaultSubject($type)] as $scope => $subject) {
                $ticked = in_array('email:' . $scope . ':' . $type, $picked, true);
                self::assertSame($ticked ? ['enabled' => 1, 'subject' => $subject, 'body' => $body] : false, $this->email($scope, $type), "{$type} at {$scope}");
            }
        }
        $codeApproved = in_array('email:0:code_approved', $picked, true);
        self::assertSame($codeApproved ? "Thanks, {fan_name}!\n{owner_name}" : false, $this->email(0, 'code_approved')['body'] ?? false);
        self::assertFalse($this->email(-1, 'code_approved'));
    }

    /** @return array<string, array{list<string>}> */
    public static function emailPlaces(): array
    {
        $global     = ['email:0:affiliate_applied', 'email:0:affiliate_approved', 'email:0:notify_code', 'email:0:code_approved'];
        $collective = ['email:-1:affiliate_applied', 'email:-1:affiliate_approved', 'email:-1:notify_code'];
        return [
            'global only'     => [$global],
            'collective only' => [$collective],
            'both'            => [[...$global, ...$collective]],
        ];
    }

    /**
     * Luster has one update email, sent when you approve a held update, and
     * Fanatically had two (Star's S9): both are offered for it, each saying when
     * Fanatically sent it, and the one picked is saved.
     *
     * @runInSeparateProcess
     */
    public function testBothOfFanaticallysUpdateEmailsAreOfferedForLustersOne(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'templates/email/update.txt'          => 'Saved, {name}',
            'templates/email/update-approved.txt' => 'Approved for {listing_title}, {name}',
        ]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        $saved    = $this->rowOf('templates/email/update.txt');
        $approved = $this->rowOf('templates/email/update-approved.txt');
        self::assertStringContainsString('name="pick[email:0:update]" value="' . $saved . '"', $page);
        self::assertStringContainsString('name="pick[email:0:update]" value="' . $approved . '"', $page);
        self::assertStringContainsString('name="pick[email:0:update]" value="" checked', $page, 'Nothing is picked until the owner picks');
        self::assertStringContainsString("Fanatically sent this when a fan's update was saved straight away.", $page);
        self::assertStringContainsString("Fanatically sent this when you approved a fan's update", $page);

        $form = $this->formForDestinations($controller, []);
        $form['pick']['email:0:update'] = (string) $approved;
        $this->post($controller, $form);

        self::assertSame('Approved for {listing_subject_or_title}, {fan_name}', $this->email(0, 'update')['body'] ?? null);
    }

    /**
     * An approval email from Fanatically has no set-password link. The preview shows
     * the sentence Luster adds, and it's saved with it.
     *
     * @runInSeparateProcess
     */
    public function testAnImportedApprovalEmailShowsAndSavesTheSentenceLusterAdds(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, ['templates/email/approved.txt' => "Hi {name}!\n\nBye,\n{owner_name}"]);

        $sentence = EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE;
        $page     = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString("Luster adds this, so they can set a password: \u{201C}{$sentence}\u{201D} With no Reset page to link to, it's left out when the email is sent.", $page);

        $this->submit($controller, [$this->rowOf('templates/email/approved.txt')]);

        self::assertSame("Hi {fan_name}!\n\n{$sentence}\n\nBye,\n{owner_name}", $this->email(0, 'approve')['body'] ?? null);
    }

    /** @runInSeparateProcess */
    public function testAnEmailWithNoLusterEmailIsListedToCopyByHandWithWhy(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            'templates/email/update-pending.txt'         => 'Waiting, {name}',
            'templates/email/reset-password.txt'         => 'Reset: {reset_link}',
            'templates/email/admin-overdue-listings.txt' => 'Overdue: {listings}',
        ]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString("Luster doesn't email the fan then, so there's nowhere for it to go.", $page);
        self::assertStringContainsString('the email Fanatically sent you to reset your own admin password', $page);
        self::assertStringContainsString("Luster's reminder about fanlistings that are overdue for an update isn't an email you can change", $page);
        self::assertStringNotContainsString('name="pick[', $page);
    }

    // -------------------------------------------------------------------------
    // Something changed between the preview and the save
    // -------------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testADestinationChangedSinceThePreviewImportsNothing(): void
    {
        [$controller, $form] = $this->previewWithTwoOfferedRows();

        // Another admin saves the collective Stats after the preview was shown.
        $this->pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('collective_stats_template', '<p>mine</p>')");
        $response = $this->post($controller, $form);

        self::assertContains('ROLLBACK', $this->pdo->statements);
        self::assertSame('<p>mine</p>', $this->setting('collective_stats_template'), 'Their template stays');
        self::assertFalse($this->email(0, 'join'), 'Nothing else was saved either');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_email_template_revisions')->fetchColumn());
        self::assertStringContainsString('Nothing was imported, because something changed since the preview: Collective: Stats', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        self::assertArrayHasKey('lstr_tpl_rescue_handle', $_SESSION);
    }

    /** @runInSeparateProcess */
    public function testAListingTemplateOrEmailEditedSinceThePreviewImportsNothing(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->pdo->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES ({$moon}, '<p>before</p>')");
        $this->upload($controller, [
            'moon/templates/stats.php' => '<p>{title}</p>',
            'templates/email/join.txt' => 'Dear {name},',
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);
        self::assertStringContainsString('its History keeps the old one', $this->previewPage($controller));
        $form = $this->formFor($controller, [$this->rowOf('moon/templates/stats.php'), $this->rowOf('templates/email/join.txt')]);

        // Moon's Stats is edited, and a global Join email saved, after the preview.
        $this->pdo->quiet("UPDATE lstr_fanlisting_settings SET stats_template = '<p>edited</p>' WHERE fanlisting_id = {$moon}");
        $this->pdo->quiet("INSERT INTO lstr_email_templates (fanlisting_id, type, subject, body) VALUES (0, 'join', 'Hi', 'Mine')");
        $this->post($controller, $form);

        self::assertSame('<p>edited</p>', $this->listingTemplate($moon));
        self::assertSame(['enabled' => 1, 'subject' => 'Hi', 'body' => 'Mine'], $this->email(0, 'join'));
        self::assertNotContains('COMMIT', $this->pdo->statements);
        $message = (string) ($_SESSION['lstr_flash_error'] ?? '');
        self::assertStringContainsString('Moon: Stats', $message);
        self::assertStringContainsString('Global email: Join Confirmation', $message);
    }

    /**
     * Another save creates the row after the apply's locked read found none: the
     * apply's plain INSERT fails as a duplicate, and nothing is saved, instead of
     * writing over it.
     *
     * @runInSeparateProcess
     */
    public function testARowCreatedJustBeforeTheSaveIsNotWrittenOver(): void
    {
        [$controller, $form] = $this->previewWithTwoOfferedRows();

        $pdo = $this->pdo;
        $pdo->beforeStatement = static function (string $sql) use ($pdo): void {
            if (str_starts_with($sql, 'INSERT INTO lstr_site_settings')) {
                $pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('collective_stats_template', '<p>theirs</p>')");
            }
        };
        $this->post($controller, $form);
        $this->pdo->beforeStatement = null;

        // One connection can't keep their row through the rollback (the real-database
        // check shows that with two); what matters here is that the apply refused.
        self::assertSame([], $this->pdo->statementsMatching('/ON DUPLICATE KEY|ON CONFLICT/'), 'Never an upsert');
        self::assertCount(1, $this->pdo->statementsMatching('/^INSERT INTO lstr_site_settings/'));
        self::assertFalse($this->email(0, 'join'));
        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertStringContainsString('something changed since the preview: Collective: Stats', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /** History is written strictly: when it can't be, nothing is saved. @runInSeparateProcess */
    public function testAHistoryThatCantBeWrittenRollsBackEverything(): void
    {
        [$controller, $form] = $this->previewWithTwoOfferedRows();

        $this->pdo->failOn = '/INSERT INTO `lstr_template_revisions`/';
        $this->post($controller, $form);
        $this->pdo->failOn = null;

        $this->assertNothingSaved();
        self::assertFalse($this->email(0, 'join'));
        self::assertStringContainsString('saving the templates failed', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /** @runInSeparateProcess */
    public function testWithoutTheHistoryTableNothingIsSaved(): void
    {
        [$controller, $form] = $this->previewWithTwoOfferedRows();
        $this->pdo->exec('DROP TABLE lstr_template_revisions');

        $this->post($controller, $form);

        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertFalse($this->setting('collective_stats_template'));
        self::assertFalse($this->email(0, 'join'));
        self::assertStringContainsString('Luster needs Migration 95', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /** @runInSeparateProcess */
    public function testARollbackThatFailsSaysSoAndKeepsThePreview(): void
    {
        [$controller, $form] = $this->previewWithTwoOfferedRows();

        $this->pdo->failOn       = '/INSERT INTO `lstr_template_revisions`/';
        $this->pdo->failRollBack = true;
        $response = $this->post($controller, $form);
        $this->pdo->failOn       = null;
        $this->pdo->failRollBack = false;

        $message = (string) ($_SESSION['lstr_flash_error'] ?? '');
        self::assertStringContainsString('couldn\'t be sure it undid everything', $message);
        self::assertStringContainsString('Collective: Stats', $message);
        self::assertStringContainsString('Global email: Join Confirmation', $message);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        self::assertArrayHasKey('lstr_tpl_rescue_handle', $_SESSION);
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertStringContainsString('rolling back failed', (string) file_get_contents($this->base . '/error.log'));
    }
}
