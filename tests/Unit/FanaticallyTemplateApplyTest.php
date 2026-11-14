<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\ZipTemplateReader;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The template rescue's upload, preview and apply steps.
 *
 * templateApply() must not trust a template preview saved before an update. A
 * preview lasts an hour; if Luster's translation rules changed in between
 * (Fanatically's lost-password email became manual-only), the stale "importable"
 * flag must not let it through. The upload reads whole-site ZIPs file by file.
 *
 * Runs in a separate process because it defines the global LUSTER_BASE (the
 * preview cache lives under LUSTER_BASE/storage/cache).
 */
final class FanaticallyTemplateApplyTest extends TestCase
{
    private const HANDLE = '0123456789abcdef0123456789abcdef';

    private string $base = '';
    private TracingPdo $pdo;

    /** Builds the app, an empty email/revision store, and the fake base dir. */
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

        $cfgPath = $this->base . '/app.php';
        file_put_contents($cfgPath, '<?php return ' . var_export(['app_url' => 'https://luster.test'], true) . ';');
        // Real repo root, so the admin views render; the preview cache lives under LUSTER_BASE.
        $app = new Application(dirname(__DIR__, 2), $cfgPath);

        // TracingPdo records every statement, so the tests can prove the email
        // table is never touched. (Checking row counts alone wouldn't: SQLite
        // can't run the MySQL-only email save, so no row would appear anyway.)
        $this->pdo = TracingPdo::memory();
        $this->pdo->exec("CREATE TABLE lstr_email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '')");
        $this->pdo->exec("CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '',
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL)");
        $this->pdo->exec("CREATE TABLE lstr_template_revisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, template_key TEXT NOT NULL,
            value TEXT NULL, saved_by_admin_id INTEGER NOT NULL DEFAULT 0, saved_at TEXT NULL)");

        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($app->getDatabase(), $this->pdo);

        return new ImportController($app);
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
     * Writes a preview cache the way templatePreview() does, with a stored
     * translation that may no longer match today's rules.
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
                'key_scope'             => 'listing',
            ], $storedTranslation)],
        ];
        $cache = $this->base . '/storage/cache/tpl_rescue_' . self::HANDLE;
        file_put_contents($cache . '.json', json_encode($payload, JSON_THROW_ON_ERROR));
        file_put_contents($cache . '.entries', json_encode($entry, JSON_THROW_ON_ERROR) . "\n");

        $_SESSION = ['lstr_admin_id' => 1, 'lstr_tpl_rescue_handle' => self::HANDLE];
    }

    /** Posts the apply form with the row picked (rows are picked by number). */
    private function apply(ImportController $controller, int $row = 0): Response
    {
        $this->pdo->statements = [];
        $request = new Request([], ['listing_id' => '1', 'selected' => [(string) $row]], ['REQUEST_METHOD' => 'POST'], [], []);
        return $controller->templateApply($request, []);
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

        $response = $this->apply($controller);

        self::assertSame([], $this->templateWrites(), 'The reset email must not be read or written');
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);

        // Follow the redirect: the preview page has to tell the owner what to do.
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = $controller->templatePreview(new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []), [])->getBody();
        self::assertStringContainsString('lostpassword.txt', $page);
        self::assertStringContainsString('Upload the ZIP again', $page);
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, 'The message is shown once, then cleared');
    }

    /** @runInSeparateProcess */
    public function testPreviewWhoseTranslationNoLongerMatchesIsSkipped(): void
    {
        $controller = $this->makeController();
        $path       = 'templates/email/join.txt';

        // Still importable today, but the preview showed different output.
        $this->writePreview($path, 'Dear {name},', [
            'translated_content'  => 'Dear {name_from_an_older_mapping},',
            'target_template_key' => 'email:join',
            'importable'          => true,
        ]);

        $this->apply($controller);

        self::assertSame([], $this->templateWrites());
        self::assertStringContainsString('join.txt', (string) ($_SESSION['lstr_flash_error'] ?? ''));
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
        self::assertSame(3, substr_count($page, 'class="importable-cb"'), 'The three Stats files are offered, nothing else');
        self::assertStringContainsString('Listing folder: site/moon', $page);
        self::assertStringContainsString('Listing folder: site/star', $page);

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

        // Row 0 is that join.txt, posted anyway.
        $this->apply($controller, 0);

        self::assertSame([], $this->templateWrites());
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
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
     * Long names full of "&" grow fivefold as HTML. Rows are picked by number and
     * long paths are shortened on the page, so it stays small.
     *
     * @runInSeparateProcess
     */
    public function testLongNamesFullOfAmpersandsStayWithinMemory(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $folder  = str_repeat('&', 740);
        $zipPath = $this->zipOf(ZipTemplateReader::MAX_TEMPLATE_FILES, static fn(int $i): string => $folder . $i . '/templates/stats.php', static fn(int $i): string => '<p>{title}</p>');

        $before   = memory_get_usage();
        $response = $this->uploadZip($controller, $zipPath);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        $page = $this->previewPage($controller);

        self::assertSame(ZipTemplateReader::MAX_TEMPLATE_FILES, substr_count($page, 'class="importable-cb"'));
        self::assertStringContainsString('&amp;&amp;...&amp;&amp;', $page, 'Long paths are shortened in the middle');
        self::assertLessThan(80 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * Two importable templates, the saved texts cut short after the first, both
     * picked: nothing may be saved from an incomplete preview.
     *
     * @return array{0: ImportController, 1: string} the controller, and the saved texts' path
     */
    private function previewWithTwoCollectiveRows(): array
    {
        $controller = $this->makeController();
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $this->pdo->upsertKey = 'setting_key';
        $this->upload($controller, [
            'templates/display/collective-stats.php' => '<p>{owned_count}</p>',
            'templates/display/stats.php'            => '<p>{title}</p>',
        ]);
        self::assertSame(2, substr_count($this->previewPage($controller), 'class="importable-cb"'));

        return [$controller, $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.entries'];
    }

    private function assertNothingImportedFromADamagedPreview(Response $response): void
    {
        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertContains('ROLLBACK', $this->pdo->statements);
        self::assertFalse($this->pdo->query("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'collective_stats_template'")->fetchColumn());
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertStringContainsString('saved preview is incomplete or damaged', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION, 'A damaged preview is thrown away');
    }

    /** @runInSeparateProcess */
    public function testAPreviewMissingAPickedFileImportsNothing(): void
    {
        [$controller, $entries] = $this->previewWithTwoCollectiveRows();
        $lines = (string) file_get_contents($entries);
        file_put_contents($entries, substr($lines, 0, (int) strpos($lines, "\n") + 1));

        $this->pdo->statements = [];
        $response = $controller->templateApply(new Request([], ['listing_id' => '1', 'selected' => ['0', '1']], ['REQUEST_METHOD' => 'POST'], [], []), []);

        $this->assertNothingImportedFromADamagedPreview($response);
    }

    /** @runInSeparateProcess */
    public function testAPreviewWithAHalfWrittenLineImportsNothing(): void
    {
        [$controller, $entries] = $this->previewWithTwoCollectiveRows();
        $lines = (string) file_get_contents($entries);
        file_put_contents($entries, substr($lines, 0, (int) strpos($lines, "\n") + 20));

        $this->pdo->statements = [];
        $response = $controller->templateApply(new Request([], ['listing_id' => '1', 'selected' => ['0', '1']], ['REQUEST_METHOD' => 'POST'], [], []), []);

        $this->assertNothingImportedFromADamagedPreview($response);
    }

    /** The form posts row numbers; the apply imports exactly the row picked. @runInSeparateProcess */
    public function testRowsArePickedByTheirNumber(): void
    {
        $controller = $this->makeController();
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $this->pdo->upsertKey = 'setting_key';
        $this->upload($controller, [
            'templates/display/stats.php'            => '<p>{title}</p>',
            'templates/display/collective-stats.php' => '<p>{owned_count}</p>',
        ]);
        $page = $this->previewPage($controller);
        self::assertSame(1, preg_match('~value="(\d+)" class="importable-cb"></td>\s*<td>\s*<code class="mono-sm">templates/display/collective-stats\.php</code>~', $page, $m));

        $this->apply($controller, (int) $m[1]);

        self::assertSame('1 template imported successfully.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame('<p>{owned_active}</p>', $this->pdo->query("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'collective_stats_template'")->fetchColumn());
        self::assertSame([], $this->pdo->statementsMatching('/lstr_fanlisting_settings/'), 'The Stats row wasn\'t picked, so nothing touched a listing');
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

        // Only PDOException used to be caught: anything else escaped with the
        // transaction still open.
        $this->pdo->beforeStatement = static function (string $sql): void {
            if (str_contains($sql, 'lstr_email_templates')) {
                throw new \RuntimeException('Something unexpected');
            }
        };

        $response = $this->apply($controller);
        $this->pdo->beforeStatement = null;

        self::assertFalse($this->pdo->inTransaction(), 'The transaction is never left open');
        self::assertContains('ROLLBACK', $this->pdo->statements);
        self::assertNotContains('COMMIT', $this->pdo->statements);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        self::assertStringContainsString('Nothing was imported', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
    }
}
