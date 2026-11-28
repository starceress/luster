<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Request;
use PHPUnit\Framework\TestCase;

/**
 * The Connect step's Test Connection answer (ImportController::testConnection()),
 * through the real controller: a connection that fails is described in Luster's
 * words, never with the database server's own message, which can name the user,
 * the host and the database.
 */
final class ImportConnectErrorTextTest extends TestCase
{
    private string $config = '';

    protected function tearDown(): void
    {
        if ($this->config !== '' && is_file($this->config)) {
            unlink($this->config);
        }
    }

    private function controller(): ImportController
    {
        $this->config = sys_get_temp_dir() . '/lstr_connect_text_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->config, '<?php return ' . var_export(['app_url' => 'https://luster.test'], true) . ';');
        return new ImportController(new Application(dirname(__DIR__, 2), $this->config));
    }

    public function testAConnectionThatFailsIsDescribedWithoutTheServersDetails(): void
    {
        // Nothing listens on port 1, so the connection is refused straight away.
        $request = new Request([], [
            'db_host' => '127.0.0.1', 'db_port' => '1', 'db_name' => 'secret_db',
            'db_user' => 'secret_user', 'db_pass' => 'secret_pass',
        ], ['REQUEST_METHOD' => 'POST'], [], []);

        $answer = json_decode($this->controller()->testConnection($request, ['source' => 'enthusiast'])->getBody(), true);

        self::assertFalse($answer['ok']);
        self::assertMatchesRegularExpression("/reference [0-9A-F]{6} in your server's PHP error log/", $answer['message']);
        foreach (['secret_db', 'secret_user', 'secret_pass', '127.0.0.1', 'SQLSTATE['] as $detail) {
            self::assertStringNotContainsString($detail, $answer['message']);
        }
        self::assertSame(ucfirst($answer['message']), $answer['message'], 'a whole message, starting with a capital');
    }
}
