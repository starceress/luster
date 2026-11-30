<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Import\SourceConnection;
use PHPUnit\Framework\TestCase;

/**
 * The Connect step's Port box, through the real controller: what the boxes turn into,
 * Luster's own port for a same-database import, the box showing what was saved, and the
 * config auto-detect handing back a port. Nothing here connects to a server.
 */
final class ImportConnectionPortTest extends TestCase
{
    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
    }

    protected function tearDown(): void
    {
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
        if ($this->tmpDir !== '') {
            array_map('unlink', glob($this->tmpDir . '/*') ?: []);
            rmdir($this->tmpDir);
        }
    }

    /** @param array<string, mixed> $config */
    private function controller(array $config = []): ImportController
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_port_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export($config + [
            'app_url' => 'https://luster.test',
            'db_host' => 'db.luster.test',
            'db_name' => 'luster_db',
            'db_user' => 'luster_user',
            'db_pass' => 'luster_pass',
        ], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('import_allow_config_reader', '1')");
        // The admin layout lists the listings.
        $pdo->exec("CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '',
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL)");
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($app->getDatabase(), $pdo);

        return new ImportController($app);
    }

    /**
     * What the Connect step makes of its boxes: [credentials, why they can't be used].
     *
     * @param array<string, string> $boxes
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    private function resolve(ImportController $controller, array $boxes): array
    {
        $method = new \ReflectionMethod(ImportController::class, 'resolveImportCredentials');
        $method->setAccessible(true);

        return $method->invoke($controller, $boxes + ['host' => '', 'port' => '', 'name' => '', 'user' => '', 'pass' => '']);
    }

    public function testBlankBoxesUseLustersOwnDatabaseOnItsOwnPort(): void
    {
        [$credentials, $error] = $this->resolve($this->controller(['db_port' => 3307]), []);

        self::assertNull($error);
        self::assertSame([
            'host'          => 'db.luster.test',
            'port'          => 3307,
            'name'          => 'luster_db',
            'user'          => 'luster_user',
            'pass'          => 'luster_pass',
            'same_database' => true,
        ], $credentials);
    }

    /**
     * The Preview's Connection line says "Same database" for it. Connect fills Luster's
     * own login in, so the boxes aren't blank any more: what says so is the mark
     * (readsLustersOwnDatabase()), never shouldUsePrimaryDatabase() on the filled-in login.
     */
    public function testLustersOwnLoginFilledInStillReadsAsTheSameDatabase(): void
    {
        $controller = $this->controller();
        $reads      = new \ReflectionMethod(ImportController::class, 'readsLustersOwnDatabase');
        $blank      = new \ReflectionMethod(ImportController::class, 'shouldUsePrimaryDatabase');

        [$own] = $this->resolve($controller, []);
        self::assertFalse($blank->invoke($controller, $own), 'filled in, so not blank');
        self::assertTrue($reads->invoke($controller, $own), 'but marked as Luster\'s own');

        [$typed] = $this->resolve($controller, ['host' => 'db.luster.test', 'name' => 'luster_db', 'user' => 'luster_user', 'pass' => 'luster_pass']);
        self::assertFalse($reads->invoke($controller, $typed), 'the same login typed in by hand is a live connection');

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/Admin/ImportController.php');
        self::assertStringContainsString('$isSameDb = $source !== \'bellabuffs\' && $this->readsLustersOwnDatabase($credentials);', $source, 'the Preview asks it');
    }

    public function testLustersOwnDatabaseWithNoPortSetIsOn3306(): void
    {
        [$credentials] = $this->resolve($this->controller(), []);

        self::assertSame(3306, $credentials['port']);
    }

    public function testLustersOwnLocalhostStaysAsLusterConnects(): void
    {
        // Luster reaches its own database through "localhost" (the socket file on Linux);
        // a same-database import goes the same way, port or not.
        [$credentials] = $this->resolve($this->controller(['db_host' => 'localhost', 'db_port' => 3307]), []);
        self::assertSame('mysql:host=localhost;port=3307;dbname=luster_db;charset=utf8mb4', SourceConnection::dsn($credentials));

        // Typed in by hand, "localhost" on another port goes over the network.
        [$credentials] = $this->resolve($this->controller(), ['host' => 'localhost', 'port' => '3307', 'name' => 'luster_db', 'user' => 'u', 'pass' => 'p']);
        self::assertSame('mysql:host=127.0.0.1;port=3307;dbname=luster_db;charset=utf8mb4', SourceConnection::dsn($credentials));
    }

    public function testAPortOnItsOwnIsntTheSameDatabase(): void
    {
        [, $error] = $this->resolve($this->controller(), ['port' => '3307']);

        self::assertSame('A database host is required.', $error);
    }

    public function testTheBoxesBecomeTheCredentials(): void
    {
        $controller = $this->controller();
        $old        = ['name' => 'old_fans', 'user' => 'fan', 'pass' => 'secret'];

        self::assertSame(
            [['host' => 'db.example.test', 'port' => 3306, 'name' => 'old_fans', 'user' => 'fan', 'pass' => 'secret'], null],
            $this->resolve($controller, ['host' => 'db.example.test'] + $old)
        );
        self::assertSame(
            [['host' => 'db.example.test', 'port' => 3310, 'name' => 'old_fans', 'user' => 'fan', 'pass' => 'secret'], null],
            $this->resolve($controller, ['host' => 'db.example.test', 'port' => '3310'] + $old)
        );
        self::assertSame(
            [['host' => 'db.example.test', 'port' => 3311, 'name' => 'old_fans', 'user' => 'fan', 'pass' => 'secret'], null],
            $this->resolve($controller, ['host' => 'db.example.test:3311'] + $old),
            'a port on the end of the host, the way Enthusiast saved it'
        );

        [, $error] = $this->resolve($controller, ['host' => 'db.example.test', 'port' => '99999'] + $old);
        self::assertSame(SourceConnection::PORT_RANGE, $error);

        // A bad host is still the first thing it says.
        [, $error] = $this->resolve($controller, ['host' => 'db example', 'port' => '99999'] + $old);
        self::assertSame('Database host contains invalid characters.', $error);
    }

    public function testTheConnectPageShowsTheSavedPortAndBlankFor3306(): void
    {
        $get = new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []);

        $_SESSION['lstr_import_credentials'] = ['host' => 'db.example.test', 'port' => 3307, 'name' => 'old_fans', 'user' => 'fan', 'pass' => 'secret'];
        $page = $this->controller()->connect($get, ['source' => 'fanupdate'])->getBody();
        self::assertMatchesRegularExpression('/<input id="db_port"[^>]*name="db_port"[^>]*value="3307"/s', $page);

        $_SESSION['lstr_import_credentials']['port'] = 3306;
        $page = $this->controller()->connect($get, ['source' => 'fanupdate'])->getBody();
        self::assertMatchesRegularExpression('/<input id="db_port"[^>]*value=""/s', $page);

        unset($_SESSION['lstr_import_credentials']);
        $page = $this->controller()->connect($get, ['source' => 'fanupdate'])->getBody();
        self::assertMatchesRegularExpression('/<input id="db_port"[^>]*value=""/s', $page, 'nothing saved yet');
    }

    public function testDetectHandsBackThePort(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_port_cfg_' . uniqid('', true);
        mkdir($this->tmpDir);
        $config = $this->tmpDir . DIRECTORY_SEPARATOR . 'config.php';
        file_put_contents($config, "<?php\nreturn [\n    'db_host' => 'db.example.test',\n    'db_port' => 3307,\n    'db_name' => 'fan_db',\n];\n");

        $request = new Request([], ['config_path' => $config], ['REQUEST_METHOD' => 'POST'], [], []);
        $answer  = json_decode($this->controller()->detectConfig($request, ['source' => 'fanatically'])->getBody(), true);

        self::assertTrue($answer['ok']);
        self::assertSame('db.example.test', $answer['host']);
        self::assertSame('3307', $answer['port']);
        self::assertSame('fan_db', $answer['name']);
    }
}
