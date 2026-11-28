<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The import report download (ImportController::downloadReport()) hands back a
 * response like every other action, instead of sending the file itself and
 * ending the request with exit().
 *
 * These run in a process of their own: a download that still called exit() would
 * end the test run there.
 */
final class ImportReportDownloadTest extends TestCase
{
    private string $config = '';

    protected function tearDown(): void
    {
        if ($this->config !== '' && is_file($this->config)) {
            unlink($this->config);
        }
        $_SESSION = [];
    }

    private function controller(): ImportController
    {
        $this->config = sys_get_temp_dir() . '/lstr_import_report_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->config, '<?php return ' . var_export(['app_url' => 'https://luster.test'], true) . ';');

        return new ImportController(new Application(dirname(__DIR__, 2), $this->config));
    }

    private static function header(Response $response, string $name): ?string
    {
        $headers = (new ReflectionProperty(Response::class, 'headers'))->getValue($response);

        return $headers[$name] ?? null;
    }

    private static function getRequest(): Request
    {
        return new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []);
    }

    #[RunInSeparateProcess]
    public function testTheReportComesBackAsADownload(): void
    {
        $controller = $this->controller();
        $result = new ImportResult([[
            'type' => 'Members', 'imported' => 2, 'skipped' => 1, 'warnings' => ['A note'],
            'errors' => [], 'skipped_items' => [['label' => "Member #40 on 'Moon'", 'reason' => 'No email address']],
        ]], [], 1.5, 'fanatically_1x');
        $report = new ImportReport(
            ImportReport::header('fanatically', 'Fanatically', 1, 'star', 'live', ['Members'], 'skip', 'none', [], '2026-11-27T10:00:00Z'),
            ImportReport::FINISHED,
            $result,
        );
        // The session's copy, as when the row couldn't hold the report.
        $_SESSION['lstr_import_run'] = ['source' => 'fanatically', 'id' => null, 'report' => $report->encode(), 'why' => 'no_table'];

        ob_start();
        $response = $controller->downloadReport(self::getRequest(), ['source' => 'fanatically']);
        $printed = (string) ob_get_clean();

        self::assertSame('', $printed, 'Nothing is sent before the response is');
        self::assertFalse($response->isRedirect());
        self::assertSame(200, $response->getStatus());
        self::assertSame($report->toText(), $response->getBody());
        self::assertSame('text/plain; charset=UTF-8', self::header($response, 'Content-Type'));
        self::assertSame('attachment; filename="luster-import-report.txt"', self::header($response, 'Content-Disposition'));
        self::assertStringContainsString("SKIPPED: Member #40 on 'Moon' — No email address", $response->getBody());
    }

    #[RunInSeparateProcess]
    public function testNoReportGoesBackToImportData(): void
    {
        $response = $this->controller()->downloadReport(self::getRequest(), ['source' => 'fanatically']);

        self::assertSame('https://luster.test/admin/import', $response->getRedirectUrl());
    }

    #[RunInSeparateProcess]
    public function testAnotherSourcesReportIsntThisOnes(): void
    {
        $controller = $this->controller();
        $report = new ImportReport(
            ImportReport::header('fanatically', 'Fanatically', 1, 'star', 'live', [], 'skip', 'none', [], '2026-11-27T10:00:00Z'),
            ImportReport::FAILED, null, 'It failed.',
        );
        $_SESSION['lstr_import_run'] = ['source' => 'fanatically', 'id' => null, 'report' => $report->encode(), 'why' => 'no_table'];

        $response = $controller->downloadReport(self::getRequest(), ['source' => 'enthusiast']);

        self::assertSame('https://luster.test/admin/import', $response->getRedirectUrl());
    }
}
