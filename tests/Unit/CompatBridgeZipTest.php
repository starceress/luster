<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\SettingsController;
use Luster\Core\Application;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Support\CompatBridge;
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
            // Its other settings (LUSTER_LA_SOURCE, LUSTER_FN_SOURCE) stay blank:
            // nothing fills them in yet (unit 6-8 adds that).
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

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function download(string $set): Response
    {
        if ($this->config === '') {
            $this->config = sys_get_temp_dir() . '/lstr_bridge_zip_' . bin2hex(random_bytes(4)) . '.php';
            file_put_contents($this->config, '<?php return ' . var_export(['app_url' => 'https://luster.test'], true) . ';');
        }
        $app = new Application(dirname(__DIR__, 2), $this->config);

        return (new SettingsController($app))->compatBridgeDownload(new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []), ['set' => $set]);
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
