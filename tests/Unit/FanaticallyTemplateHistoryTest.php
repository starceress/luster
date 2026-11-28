<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Request;
use Luster\Import\ImportReport;
use Luster\Import\TemplateCoverage;
use Luster\Repositories\ImportRunRepo;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Tests\Unit\Support\RunsTemplateRescue;
use PHPUnit\Framework\TestCase;

/**
 * A Fanatically template import keeps a history row (Phase 7, plan design A, "A
 * template import gets a history row too"): its coverage, every destination it
 * saved, never cut, and a report of what it saved, what it didn't and what's left
 * to do, by file name, never with a template's text.
 *
 * Runs in a separate process because it defines the global LUSTER_BASE (the
 * template rescue's preview cache lives under it).
 */
final class FanaticallyTemplateHistoryTest extends TestCase
{
    use RunsTemplateRescue;

    /**
     * Migrations 117 and 118's table on the import's own connection. Who ran the
     * import is the upload's own admin: RunsTemplateRescue's upload() starts a
     * session as admin 1.
     */
    private function historyTable(): void
    {
        $this->pdo->exec("CREATE TABLE lstr_import_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, source_key TEXT NOT NULL DEFAULT '',
            admin_id INTEGER NOT NULL DEFAULT 0, started_at TEXT NOT NULL, finished_at TEXT NULL,
            outcome TEXT NOT NULL DEFAULT 'running', imported INTEGER NULL, skipped INTEGER NULL, problems INTEGER NULL,
            pictures_missing INTEGER NULL, report TEXT NULL, coverage TEXT NULL, checks TEXT NULL,
            lease TEXT NOT NULL DEFAULT '')");
        $this->pdo->exec('CREATE TABLE lstr_admin_users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL)');
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
    }

    /** @return list<array<string, mixed>> */
    private function historyRows(): array
    {
        return $this->pdo->query('SELECT * FROM lstr_import_runs ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * 200 fanlisting folders, each with a Stats page of its own, and the site-wide
     * Stats: every one imported, and the row's coverage names every listing.
     *
     * @runInSeparateProcess
     */
    public function testATwoHundredFolderImportKeepsItsWholeCoverage(): void
    {
        $controller = $this->makeController();
        $this->historyTable();
        $files = [
            'fanatically/admin/default-templates/display/stats.php' => '<p>Stock {title}</p>',
            'fanatically/templates/display/stats.php'               => '<p>Site-wide words {title}</p>',
        ];
        $ids = [];
        $this->pdo->beginTransaction();
        for ($i = 1; $i <= 200; $i++) {
            $ids[]                                    = $this->addListing('Listing ' . $i, 'https://site.net/f' . $i . '/');
            $files['f' . $i . '/templates/stats.php'] = '<p>Secret folder words ' . $i . ' {title}</p>';
        }
        $this->pdo->commit();
        $this->upload($controller, $files);
        $_SESSION['lstr_admin_username'] = 'star';
        // Every folder on the page matched to a listing of its own.
        $this->postFolders($controller, ['listing' => array_map('strval', $ids), 'scope' => $this->scopeOf($this->previewPage($controller))]);
        self::assertSame('Folder matches saved: 200 of 200 folders will be imported.', $_SESSION['lstr_flash_success'] ?? null);

        $this->post($controller, $this->formForEverything($controller));

        self::assertStringStartsWith('Imported 201 templates', (string) ($_SESSION['lstr_flash_success'] ?? ''), (string) ($_SESSION['lstr_flash_error'] ?? ''));
        $rows = $this->historyRows();
        self::assertCount(1, $rows, 'one history row for the import');
        $row = $rows[0];
        self::assertSame(ImportRunRepo::TEMPLATES, $row['source']);
        self::assertSame(ImportReport::FINISHED, $row['outcome']);
        self::assertSame(1, (int) $row['admin_id']);
        self::assertNotNull($row['finished_at']);
        self::assertSame(201, (int) $row['imported']);
        self::assertSame(0, (int) $row['problems']);

        $coverage = TemplateCoverage::fromJson((string) $row['coverage']);
        self::assertCount(201, $coverage->saved, 'every destination saved, none cut');
        $listings = $coverage->listings();
        ksort($listings);
        self::assertSame($ids, array_keys($listings), 'all 200 listings');
        foreach ($listings as $keys) {
            self::assertSame(['stats_template'], $keys);
        }
        self::assertTrue($coverage->siteWide());
        self::assertTrue($coverage->globalTemplates());
        self::assertContains(['type' => 'site', 'key' => 'listing_default_stats_template', 'scope' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'label' => 'Global Templates: Stats'], $coverage->saved);
        self::assertContains(['type' => 'listing', 'key' => 'stats_template', 'scope' => $ids[199], 'label' => 'Listing 200: Stats'], $coverage->saved);

        $report = ImportReport::fromJson((string) $row['report']);
        self::assertSame(ImportRunRepo::TEMPLATES, $report->header['source']);
        self::assertSame('star', $report->header['admin']);
        self::assertSame('template_zip', $report->header['connection']);
        self::assertSame(201, $report->result?->totalImported());
        self::assertStringNotContainsString('Secret folder words', (string) $row['report'], "never a template's text");
        self::assertStringNotContainsString('Site-wide words', (string) $row['report']);
        self::assertStringContainsString('Saved: Listing 200: Stats', (string) $row['report']);

        // Its page, from the history.
        $page = $controller->showRun(new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []), ['id' => (string) $row['id']])->getBody();
        self::assertStringContainsString('Your templates came over.', $page);
        self::assertStringContainsString('201 saved', $page);
        self::assertStringNotContainsString('Old pages', $page, 'a template import has no bridges of its own');
    }

    /**
     * What wasn't saved, or is left to do, is in the row's report by file name and
     * why: a file only Fanatically can run, and one picked that came out the same as
     * the Global Template imported with it.
     *
     * @runInSeparateProcess
     */
    public function testTheRowSaysWhatWasntSavedAndWhatsLeftToCopy(): void
    {
        $controller = $this->makeController();
        $this->historyTable();
        $moon = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'fanatically/admin/default-templates/display/stats.php' => '<p>Stock {title}</p>',
            'fanatically/templates/display/stats.php'               => '<p>Same {title}</p>',
            'moon/templates/stats.php'                               => '<p>Same {title}</p>',
            'moon/templates/join.php'                                => '<?php echo "php in a template"; ?>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);

        $this->post($controller, $this->formForEverything($controller));

        $rows = $this->historyRows();
        self::assertCount(1, $rows);
        $report = ImportReport::fromJson((string) $rows[0]['report']);
        $byType = array_column($report->result?->rows ?? [], null, 'type');
        self::assertSame(1, $byType['Templates saved']['imported']);
        self::assertSame([['label' => 'Moon: Stats', 'reason' => 'Not saved: it came out the same as the Global Template you imported, and this listing had no template of its own, so it shows that one.']], $byType['Templates saved']['skipped_items']);
        self::assertArrayHasKey('Copy by hand', $byType);
        self::assertSame('moon/templates/join.php  (listing folder moon)', $byType['Copy by hand']['skipped_items'][0]['label']);
        self::assertSame('It has PHP in it.', $byType['Copy by hand']['skipped_items'][0]['reason']);
        self::assertStringNotContainsString('php in a template', (string) $rows[0]['report']);

        $coverage = TemplateCoverage::fromJson((string) $rows[0]['coverage']);
        self::assertSame([$moon => ['stats_template']], $coverage->listings(), 'a listing shown the Global Template it was imported with counts');
        self::assertCount(1, $coverage->sameAsGlobal);
    }

    /**
     * A ZIP can name a file by a full server path, a Windows drive, a path that climbs
     * out with "..", a network share or an address. The reader refuses those, and the
     * kept row names each by its file name only: never the folders above it, nor a
     * host.
     *
     * @runInSeparateProcess
     */
    public function testAFileNamedByAFullPathIsKeptByItsFileNameOnly(): void
    {
        $controller = $this->makeController();
        $this->historyTable();
        $moon = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'fanatically/admin/default-templates/display/stats.php'       => '<p>Stock {title}</p>',
            'moon/templates/stats.php'                                     => '<p>Moon {title}</p>',
            '/home/private-account/public_html/moon/templates/join.php'    => '<p>join</p>',
            'C:\\Users\\private-account\\site\\templates\\update.php'      => '<p>update</p>',
            '../../private-account/templates/reset.php'                    => '<p>reset</p>',
            // A network share, a web address and a file address: their hosts too.
            '//private-server/private-share/moon/templates/links.php'      => '<p>links</p>',
            'https://private-source.example/private-folder/moon/templates/codes.php' => '<p>codes</p>',
            'file:///private-root/fanatically/templates/display/affiliates.php'      => '<p>affiliates</p>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);

        $this->post($controller, $this->formForEverything($controller));

        $rows = $this->historyRows();
        self::assertCount(1, $rows, (string) ($_SESSION['lstr_flash_error'] ?? ''));
        $report = ImportReport::fromJson((string) $rows[0]['report']);
        $byType = array_column($report->result?->rows ?? [], null, 'type');
        $labels = array_column($byType["Files Luster couldn't read"]['skipped_items'] ?? [], 'label');
        sort($labels);
        self::assertSame(["\u{2026}/affiliates.php", "\u{2026}/codes.php", "\u{2026}/join.php", "\u{2026}/links.php", "\u{2026}/reset.php", "\u{2026}/update.php"], $labels);
        self::assertStringNotContainsString('private-', (string) $rows[0]['report']);
        self::assertStringNotContainsString('public_html', (string) $rows[0]['report']);

        $request = new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []);
        self::assertStringNotContainsString('private-', $controller->showRun($request, ['id' => (string) $rows[0]['id']])->getBody());
        self::assertStringNotContainsString('private-', $controller->runReport($request, ['id' => (string) $rows[0]['id']])->getBody());
    }

    /**
     * Without the migration there's no row, and the templates are saved anyway.
     *
     * @runInSeparateProcess
     */
    public function testWithoutTheHistoryTableTheTemplatesAreStillSaved(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'fanatically/admin/default-templates/display/stats.php' => '<p>Stock {title}</p>',
            'moon/templates/stats.php'                               => '<p>Moon {title}</p>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);

        $this->post($controller, $this->formForEverything($controller));

        self::assertSame('<p>Moon {listing_title}</p>', $this->listingTemplate($moon));
        self::assertStringStartsWith('Imported 1 template', (string) ($_SESSION['lstr_flash_success'] ?? ''));
    }
}
