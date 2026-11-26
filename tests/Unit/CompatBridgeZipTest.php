<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\SettingsController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Support\CompatBridge;
use PDO;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use ZipArchive;

/**
 * The bridge ZIPs from Admin, Collective, Migration & Bridges
 * (SettingsController::compatBridgeDownload()). Each one holds luster-bridge.php
 * with this Luster's folder filled in, every wrapper of its set exactly as it is
 * in public/compat/<set>/, and nothing else. No temporary file is left behind.
 *
 * The tests that download run in a process of their own, because the download
 * reads LUSTER_BASE and other tests define it for folders of their own.
 */
final class CompatBridgeZipTest extends TestCase
{
    private string $config = '';
    private string $fakeBase = '';

    protected function tearDown(): void
    {
        if ($this->config !== '' && is_file($this->config)) {
            unlink($this->config);
        }
        if ($this->fakeBase !== '' && is_dir($this->fakeBase)) {
            foreach (['codesort/luster-bridge.php', 'codesort/show-codes.php', 'codesort', ''] as $part) {
                $path = $this->fakeBase . '/public/compat/' . $part;
                is_dir($path) ? rmdir($path) : unlink($path);
            }
            rmdir($this->fakeBase . '/public');
            rmdir($this->fakeBase);
        }
    }

    #[RunInSeparateProcess]
    public function testEachZipHoldsItsWrappersAndAFilledInBridge(): void
    {
        $root = dirname(__DIR__, 2);
        define('LUSTER_BASE', $root);
        $leftBefore = $this->temporaryZips();

        foreach (CompatBridgeTest::PREFIXES as $set => $prefix) {
            $response = $this->download($set);

            self::assertSame(200, $response->getStatus(), "the {$set} ZIP downloads");
            self::assertSame('application/zip', $this->header($response, 'Content-Type'));
            self::assertSame('attachment; filename="luster-' . $set . '-bridge.zip"', $this->header($response, 'Content-Disposition'));

            $entries = $this->entries($response->getBody());

            $expected = ['luster-bridge.php'];
            foreach (array_merge(array_keys(CompatBridge::FILES[$set]), CompatBridgeTest::WITHOUT_BRIDGE[$set] ?? []) as $key) {
                $expected[] = $prefix . $key . '.php';
            }
            $names = array_keys($entries);
            sort($expected);
            sort($names);
            self::assertSame($expected, $names, "the {$set} ZIP holds every wrapper and luster-bridge.php, and nothing else");

            $folder = $root . '/public/compat/' . $set;
            foreach ($entries as $name => $bytes) {
                if ($name !== 'luster-bridge.php') {
                    self::assertSame(file_get_contents($folder . '/' . $name), $bytes, "{$set}/{$name} is in the ZIP exactly as it is");
                }
            }

            // The bridge is its template with only the LUSTER_PATH line filled in.
            // Its other settings stay blank: only an address that asks for one
            // fills it in (testASourceIdInTheAddressFillsThatBridgesSetting()).
            $path   = var_export(str_replace('\\', '/', $root), true);
            $bridge = $entries['luster-bridge.php'];
            self::assertSame(str_replace("'%%LUSTER_PATH%%'", $path, (string) file_get_contents($folder . '/luster-bridge.php')), $bridge);
            self::assertStringContainsString("define('LUSTER_PATH', {$path});", $bridge, "the {$set} bridge points at this Luster");
            self::assertStringNotContainsString('%%', $bridge);
        }

        self::assertSame($leftBefore, $this->temporaryZips(), 'No temporary ZIP is left behind');
    }

    /** A bridge that would still say %%LUSTER_PATH%% is never sent: owners would get "doesn't point at a Luster folder". */
    #[RunInSeparateProcess]
    public function testABridgeTemplateWithoutItsLusterPathLineStopsTheDownload(): void
    {
        $this->fakeBase = sys_get_temp_dir() . '/luster_zip_test_' . bin2hex(random_bytes(4));
        mkdir($this->fakeBase . '/public/compat/codesort', 0777, true);
        file_put_contents($this->fakeBase . '/public/compat/codesort/luster-bridge.php', "<?php\ndefine('LUSTER_PATH', '/somewhere/else');\n");
        file_put_contents($this->fakeBase . '/public/compat/codesort/show-codes.php', "<?php\necho 'codes';\n");
        define('LUSTER_BASE', $this->fakeBase);
        $leftBefore = $this->temporaryZips();

        $response = $this->download('codesort');

        self::assertSame(500, $response->getStatus());
        self::assertStringContainsString('The bridge template has no LUSTER_PATH line to fill in.', $response->getBody());
        self::assertStringNotContainsString($this->fakeBase, $response->getBody(), 'No server path on the page');
        self::assertSame($leftBefore, $this->temporaryZips());
    }

    public function testAnUnknownSetIsNotFound(): void
    {
        foreach (['wordpress', '', '../compat/codesort', 'CodeSort'] as $set) {
            self::assertSame(404, $this->download($set)->getStatus(), "'{$set}' isn't a bridge");
        }
    }

    /**
     * Unit 6-8b: ?via=<Source ID> fills the Listing Admin, Enthusiast and CodeSort
     * bridges' "moved through Fanatically" setting, and ?source=<Source ID> the
     * Fanatically bridge's LUSTER_FN_SOURCE. Nothing else in the ZIP changes, and
     * a blank one is the usual bridge.
     */
    #[RunInSeparateProcess]
    public function testASourceIdInTheAddressFillsThatBridgesSetting(): void
    {
        $root = dirname(__DIR__, 2);
        define('LUSTER_BASE', $root);
        $pdo  = self::linksDatabase([[10, 'fanatically:site-a', '1'], [10, 'fn-la:site-a', '7'], [11, 'fn-enth:site-a', '3']]);
        $path = var_export(str_replace('\\', '/', $root), true);

        $settings = [
            'listing-admin' => ['via', 'LUSTER_LA_VIA_FANATICALLY'],
            'enthusiast'    => ['via', 'LUSTER_ENTH_VIA_FANATICALLY'],
            'codesort'      => ['via', 'LUSTER_CS_VIA_FANATICALLY'],
            'fanatically'   => ['source', 'LUSTER_FN_SOURCE'],
        ];
        foreach ($settings as $set => [$param, $setting]) {
            $plain    = $this->entries($this->download($set)->getBody());
            $response = $this->download($set, [$param => 'site-a'], $pdo);

            self::assertSame(200, $response->getStatus(), "the {$set} ZIP downloads with ?{$param}=");
            $entries  = $this->entries($response->getBody());
            $template = (string) file_get_contents($root . '/public/compat/' . $set . '/luster-bridge.php');
            self::assertSame(1, substr_count($template, "define('{$setting}', '');"), "the {$set} template has one {$setting} line");
            self::assertSame(
                str_replace(["'%%LUSTER_PATH%%'", "define('{$setting}', '');"], [$path, "define('{$setting}', 'site-a');"], $template),
                $entries['luster-bridge.php'],
                "only LUSTER_PATH and {$setting} are filled in"
            );
            unset($plain['luster-bridge.php'], $entries['luster-bridge.php']);
            self::assertSame($plain, $entries, "the {$set} wrappers are the same as in the usual ZIP");

            $blank = $this->entries($this->download($set, [$param => ''], $pdo)->getBody());
            self::assertSame(str_replace("'%%LUSTER_PATH%%'", $path, $template), $blank['luster-bridge.php'], "a blank ?{$param}= is the usual bridge");
        }

        // The other kind of link is enough for the old scripts' bridges: Fanatically's
        // own numbers are the lookup's second step.
        $onlyOwn = self::linksDatabase([[10, 'fanatically:site-b', '1']]);
        self::assertSame(200, $this->download('enthusiast', ['via' => 'site-b'], $onlyOwn)->getStatus());

        // Unit 6-8b, round 1: a site whose import brought only joined listings and
        // categories has import records and no listing link. Its Fanatically pages read
        // those records, so its Fanatically bridge downloads with its Source ID.
        $onlyRecords = self::linksDatabase([[10, 'fanatically:site-a', '1']], [['fanatically:site-r', 'joined', '4'], ['fanatically:site-r', 'category', '1']]);
        $response    = $this->download('fanatically', ['source' => 'site-r'], $onlyRecords);
        self::assertSame(200, $response->getStatus(), 'a site with only import records gets its Fanatically bridge');
        self::assertStringContainsString("define('LUSTER_FN_SOURCE', 'site-r');", $this->entries($response->getBody())['luster-bridge.php']);
    }

    /** C10: a Source ID that can't be used is refused, never quietly left out of the bridge. */
    #[RunInSeparateProcess]
    public function testASourceIdThatCantBeUsedIsRefused(): void
    {
        define('LUSTER_BASE', dirname(__DIR__, 2));
        ini_set('error_log', sys_get_temp_dir() . '/lstr_bridge_zip_log_' . bin2hex(random_bytes(4)) . '.txt');
        $pdo = self::linksDatabase([
            [10, 'fanatically:site-a', '1'], [10, 'fn-la:site-a', '7'],
            [11, 'listing-admin:site-z', '7'], [11, 'fn-la:site-y', '7'],
        ], [['fanatically:site-r', 'joined', '4'], ['listing-admin:site-y', 'category', '1']]);
        $broken = new PDO('sqlite::memory:');
        $broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $leftBefore = $this->temporaryZips();

        $cases = [
            ['listing-admin', ['via' => 'Site A'], $pdo, "That isn't a valid Source ID, so the Listing Admin bridge wasn't downloaded."],
            ['enthusiast', ['via' => ['site-a']], $pdo, "That isn't a valid Source ID, so the Enthusiast bridge wasn't downloaded."],
            ['codesort', ['via' => str_repeat('a', 37)], $pdo, "That isn't a valid Source ID, so the CodeSort bridge wasn't downloaded."],
            ['fanatically', ['source' => '../site-a'], $pdo, "That isn't a valid Source ID, so the Fanatically bridge wasn't downloaded."],
            ['listing-admin', ['via' => 'site-z'], $pdo, "Luster has nothing imported from a Fanatically site with Source ID site-z that the Listing Admin bridge uses, so it wasn't downloaded."],
            ['enthusiast', ['via' => 'site-y'], $pdo, "Luster has nothing imported from a Fanatically site with Source ID site-y that the Enthusiast bridge uses, so it wasn't downloaded."],
            ['fanatically', ['source' => 'site-y'], $pdo, "Luster has nothing imported from a Fanatically site with Source ID site-y that the Fanatically bridge uses, so it wasn't downloaded."],
            // A site with only import records has nothing the old scripts' bridges read.
            ['listing-admin', ['via' => 'site-r'], $pdo, "Luster has nothing imported from a Fanatically site with Source ID site-r that the Listing Admin bridge uses, so it wasn't downloaded."],
            ['codesort', ['via' => 'site-r'], $pdo, "Luster has nothing imported from a Fanatically site with Source ID site-r that the CodeSort bridge uses, so it wasn't downloaded."],
            ['listing-admin', ['source' => 'site-a'], $pdo, "The Listing Admin bridge download takes ?via=, not ?source=, so it wasn't downloaded."],
            ['fanatically', ['via' => 'site-a'], $pdo, "The Fanatically bridge download takes ?source=, not ?via=, so it wasn't downloaded."],
            ['codesort', ['via' => 'site-a'], $broken, "Luster couldn't read its listing links to check Source ID site-a, so the CodeSort bridge wasn't downloaded. Try again."],
        ];
        foreach ($cases as [$set, $query, $db, $message]) {
            $_SESSION = [];
            $response = $this->download($set, $query, $db);

            $shown = var_export($query, true);
            self::assertTrue($response->isRedirect(), "{$set} {$shown} is refused");
            self::assertSame('https://luster.test/admin/collective/fanatically-bridges', $response->getRedirectUrl());
            self::assertSame($message, substr((string) ($_SESSION['lstr_flash_error'] ?? ''), 0, strlen($message)), "{$set} {$shown} says why");
        }

        self::assertSame($leftBefore, $this->temporaryZips(), 'No temporary ZIP is left behind');
    }

    /** A template without the setting's line can't be filled in, so nothing is sent. */
    #[RunInSeparateProcess]
    public function testABridgeTemplateWithoutTheSettingsLineStopsTheDownload(): void
    {
        $this->fakeBase = sys_get_temp_dir() . '/luster_zip_test_' . bin2hex(random_bytes(4));
        mkdir($this->fakeBase . '/public/compat/codesort', 0777, true);
        file_put_contents($this->fakeBase . '/public/compat/codesort/luster-bridge.php', "<?php\ndefine('LUSTER_PATH', '%%LUSTER_PATH%%');\n");
        file_put_contents($this->fakeBase . '/public/compat/codesort/show-codes.php', "<?php\necho 'codes';\n");
        define('LUSTER_BASE', $this->fakeBase);

        $response = $this->download('codesort', ['via' => 'site-a'], self::linksDatabase([[10, 'fn-la:site-a', '7']]));

        self::assertSame(500, $response->getStatus());
        self::assertStringContainsString('The bridge template has no LUSTER_CS_VIA_FANATICALLY line to fill in.', $response->getBody());
        self::assertSame(200, $this->download('codesort')->getStatus(), 'without ?via= it downloads as it always has');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * @param array<string, mixed> $query The address's query.
     * @param PDO|null             $pdo   This Luster's database, for a download that reads it.
     */
    private function download(string $set, array $query = [], ?PDO $pdo = null): Response
    {
        if ($this->config === '') {
            $this->config = sys_get_temp_dir() . '/lstr_bridge_zip_' . bin2hex(random_bytes(4)) . '.php';
            file_put_contents($this->config, '<?php return ' . var_export(['app_url' => 'https://luster.test'], true) . ';');
        }
        $app = new Application(dirname(__DIR__, 2), $this->config);
        if ($pdo !== null) {
            (new ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $pdo);
        }

        return (new SettingsController($app))->compatBridgeDownload(new Request($query, [], ['REQUEST_METHOD' => 'GET'], [], []), ['set' => $set]);
    }

    /**
     * A database with only the listing links and import records tables, holding
     * $links and $records.
     *
     * @param list<array{0: int, 1: string, 2: string}>    $links   Luster listing, source, old number.
     * @param list<array{0: string, 1: string, 2: string}> $records Source, entity, old number.
     */
    private static function linksDatabase(array $links, array $records = []): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE lstr_listing_external_refs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL, source TEXT NOT NULL,
            external_id TEXT NOT NULL, external_slug_or_url TEXT NOT NULL DEFAULT \'\', UNIQUE (source, external_id)
        )');
        $pdo->exec("CREATE TABLE lstr_import_records (
            id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, entity TEXT NOT NULL, external_id TEXT NOT NULL,
            placement TEXT NOT NULL DEFAULT '', target_id INTEGER NOT NULL, fingerprint TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NULL,
            UNIQUE (source, entity, external_id, placement))");
        $insert = $pdo->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)');
        foreach ($links as $link) {
            $insert->execute($link);
        }
        $insert = $pdo->prepare('INSERT INTO lstr_import_records (source, entity, external_id, target_id) VALUES (?, ?, ?, 1)');
        foreach ($records as $record) {
            $insert->execute($record);
        }

        return $pdo;
    }

    private function header(Response $response, string $name): ?string
    {
        $headers = (new ReflectionProperty(Response::class, 'headers'))->getValue($response);

        return $headers[$name] ?? null;
    }

    /**
     * Every entry of a ZIP, name => bytes.
     *
     * @return array<string, string>
     */
    private function entries(string $zipBytes): array
    {
        $file = sys_get_temp_dir() . '/lstr_bridge_zip_read_' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($file, $zipBytes);

        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            unlink($file);
            throw new RuntimeException("The download isn't a ZIP.");
        }

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($file);

        return $entries;
    }

    /** @return list<string> */
    private function temporaryZips(): array
    {
        $found = glob(sys_get_temp_dir() . '/luster_compat_bridge_*') ?: [];
        sort($found);

        return $found;
    }
}
