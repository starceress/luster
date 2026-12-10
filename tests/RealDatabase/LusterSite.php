<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use FilesystemIterator;
use Luster\Core\Config;
use Luster\Core\Database;
use PDO;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * One throwaway Luster site: its own copy of the code, its own database and its own
 * web server. The installer writes config/app.php and storage/.installed, so it has
 * to be a copy. Your real config, uploads and database are never touched.
 */
final class LusterSite
{
    public const ADMIN_USER     = 'realdbowner';
    public const ADMIN_PASSWORD = 'a-long-throwaway-password';

    /** What a database failure looks like in a log. */
    private const DATABASE_ERROR = '/SQLSTATE\[|PDOException|Illegal mix of collations|PHP Fatal error|Uncaught /';

    public readonly string $root;
    public readonly string $database;
    public readonly string $url;
    public readonly Browser $browser;

    /** @var resource|null */
    private $webServer = null;

    private readonly int $port;
    private readonly string $errorLog;
    private int $errorLogRead = 0;
    private int $errorRowsRead = 0;
    private ?PDO $pdo = null;

    public function __construct(private readonly DatabaseServer $server, string $workFolder, string $label)
    {
        $this->root = $workFolder . '/' . $label;
        mkdir($this->root, 0777, true);

        $this->errorLog = $workFolder . '/' . $label . '-php-errors.log';
        $this->database = $server->createDatabase($label);
        $this->port     = self::freePort();
        $this->url      = 'http://127.0.0.1:' . $this->port;
        $this->browser  = new Browser($this->url);
    }

    public static function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    // -----------------------------------------------------------------------
    // Putting the code in place
    // -----------------------------------------------------------------------

    /** Copies today's code here. On a site that's already installed, that's an update. */
    public function useCurrentCode(): void
    {
        // An update removes code that no longer exists, so an old add-on can't linger.
        foreach (['src', 'templates', 'install'] as $folder) {
            self::removeFolder($this->root . '/' . $folder);
        }

        self::copyFolder(self::repoRoot(), $this->root, true);
        $this->finishFolders();
    }

    /** Puts an older version of Luster here, straight from git. */
    public function useCodeFrom(string $gitRef): void
    {
        $tar = $this->root . '.tar';
        self::runOrThrow(['git', '-C', self::repoRoot(), 'archive', '--format=tar', '-o', $tar, $gitRef]);
        (new PharData($tar))->extractTo($this->root, null, true);
        unlink($tar);

        self::copyFolder(self::repoRoot() . '/vendor', $this->root . '/vendor', false);
        $this->finishFolders();
    }

    private function finishFolders(): void
    {
        foreach (['storage', 'storage/logs', 'storage/cache', 'storage/sessions'] as $folder) {
            if (!is_dir($this->root . '/' . $folder)) {
                mkdir($this->root . '/' . $folder, 0777, true);
            }
        }

        // A stand-in for the owner's own page that an embed gets included from.
        file_put_contents($this->root . '/embed-host.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            $luster_fanlisting_id = (int) ($_GET['listing'] ?? 0);
            // The KIM list's grouped view, or one listing's sign-ups (TemplateContractsCheck).
            if (isset($_GET['kim_group'])) {
                $luster_kim_group_by_subject = true;
            }
            if (isset($_GET['kim_subject'])) {
                $luster_kim_subject_id = $luster_fanlisting_id;
            }
            // The Owned page's status choice (TemplateCatalogCheck: every section at once).
            if (isset($_GET['status'])) {
                $luster_status = (string) $_GET['status'];
            }
            if (isset($_GET['exclude_pending'])) {
                $luster_exclude_pending = $_GET['exclude_pending'] === '1';
            }
            include __DIR__ . '/public/embed/' . basename((string) ($_GET['embed'] ?? '')) . '.php';
            PHP);
    }

    private static function copyFolder(string $from, string $to, bool $leaveOutPrivate): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0777, true);
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($items as $item) {
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($from) + 1));
            if ($leaveOutPrivate && self::isLeftOut($relative)) {
                continue;
            }

            $target = $to . '/' . $relative;
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0777, true);
                }
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }

    /** Anything belonging to a real install, and anything a site doesn't need to run. */
    private static function isLeftOut(string $relative): bool
    {
        $top = explode('/', $relative, 2)[0];

        if (str_starts_with($top, '.') || in_array($top, ['docs', 'samples', 'tests', 'dist', 'node_modules', 'storage'], true)) {
            return true;
        }
        if ($relative === 'config/app.php') {
            return true;
        }

        return str_starts_with($relative, 'public/uploads/') && is_file(self::repoRoot() . '/' . $relative) && basename($relative) !== '.htaccess';
    }

    // -----------------------------------------------------------------------
    // The web server
    // -----------------------------------------------------------------------

    /**
     * @param list<string> $extraSettings More php.ini settings for this server, like
     *                                    'output_buffering=0' (CompatBridgesCheck).
     */
    public function startWebServer(array $extraSettings = []): void
    {
        $extra = [];
        foreach ($extraSettings as $setting) {
            $extra[] = '-d';
            $extra[] = $setting;
        }

        $command = array_merge(
            [PHP_BINARY],
            $this->phpSettings(),
            $extra,
            ['-d', 'session.save_path=' . $this->root . '/storage/sessions'],
            ['-S', '127.0.0.1:' . $this->port, '-t', $this->root, __DIR__ . '/router.php'],
        );

        $accessLog = dirname($this->root) . '/web-server-access.log';
        $process   = proc_open($command, [1 => ['file', $accessLog, 'a'], 2 => ['file', $accessLog, 'a']], $pipes, $this->root);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the web server.');
        }
        $this->webServer = $process;

        $this->waitForWebServer();
    }

    public function stopWebServer(): void
    {
        if (is_resource($this->webServer)) {
            proc_terminate($this->webServer);
            proc_close($this->webServer);
        }
        $this->webServer = null;
    }

    /**
     * Sends PHP's errors to a file we can read, and stops any email leaving this
     * machine: mail goes to a program that does nothing, or a port nothing listens on.
     *
     * @return list<string>
     */
    private function phpSettings(): array
    {
        $settings = ['-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $this->errorLog];

        if (PHP_OS_FAMILY === 'Windows') {
            return array_merge($settings, ['-d', 'sendmail_path=', '-d', 'SMTP=127.0.0.1', '-d', 'smtp_port=1']);
        }

        return array_merge($settings, ['-d', 'sendmail_path=/bin/true']);
    }

    private function waitForWebServer(): void
    {
        for ($try = 0; $try < 100; $try++) {
            $curl = curl_init($this->url . '/');
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2]);
            if (curl_exec($curl) !== false) {
                return;
            }
            usleep(100_000);
        }

        throw new RuntimeException('The web server never started.');
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Could not find a free port.');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    // -----------------------------------------------------------------------
    // What an owner does
    // -----------------------------------------------------------------------

    /** Goes through the real install wizard, one screen at a time. */
    public function runInstaller(): void
    {
        $token = $this->browser->get('/install/')->hiddenValue('lstr_install_token');
        if ($token === '') {
            throw new RuntimeException('The installer page did not load properly.');
        }

        $send = fn(array $fields): Page => $this->browser->post('/install/', $fields + ['lstr_install_token' => $token]);

        $send(['install_step' => '1']);
        $send([
            'install_step' => '2',
            'db_host'      => $this->server->host,
            'db_port'      => (string) $this->server->port,
            'db_name'      => $this->database,
            'db_user'      => $this->server->user,
            'db_pass'      => $this->server->password,
        ]);
        $send(['install_step' => '23']);
        $send([
            'install_step'           => '3',
            'app_url'                => $this->url . '/public',
            'site_url'               => $this->url . '/public',
            'site_name'              => 'Real Database Check',
            'owner_name'             => 'Check Owner',
            'owner_email'            => 'owner@example.com',
            'admin_username'         => self::ADMIN_USER,
            'admin_email'            => 'owner@example.com',
            'admin_password'         => self::ADMIN_PASSWORD,
            'admin_password_confirm' => self::ADMIN_PASSWORD,
        ]);
        $last = $send(['install_step' => '4']);

        if (!is_file($this->root . '/storage/.installed')) {
            throw new RuntimeException('The installer did not finish. ' . $last->excerpt(600));
        }
    }

    public function logIn(): void
    {
        $this->browser->get('/public/admin/login');
        $page = $this->browser->post('/public/admin/login', [
            'username' => self::ADMIN_USER,
            'password' => self::ADMIN_PASSWORD,
        ]);

        if ($page->status !== 200 || str_contains($page->url, '/login')) {
            throw new RuntimeException('Logging in failed. ' . $page->excerpt(600) . ' PHP said: ' . $this->lastPhpErrors());
        }
    }

    /** The end of PHP's error log, to explain a page that came back blank. */
    private function lastPhpErrors(): string
    {
        if (!is_file($this->errorLog)) {
            return '(nothing logged)';
        }

        $lines = preg_split('/\R/', trim((string) file_get_contents($this->errorLog))) ?: [];

        return implode(' | ', array_slice($lines, -4));
    }

    /**
     * Presses the button on the real migration page.
     *
     * @return array{applied: int, errors: list<string>}
     */
    public function runMigrations(): array
    {
        $this->browser->get('/public/migrate/');
        $page = $this->browser->post('/public/migrate/');

        if ($page->status !== 200) {
            throw new RuntimeException('The migration page failed. ' . $page->excerpt(600) . ' PHP said: ' . $this->lastPhpErrors());
        }

        preg_match_all('#mig-item--err.*?<div class="mig-text">(.*?)</div>#s', $page->body, $errors);

        return [
            'applied' => substr_count($page->body, 'mig-item--ok'),
            'errors'  => array_map(static fn(string $e): string => trim(strip_tags($e)), $errors[1]),
        ];
    }

    /** Runs public/cron.php the way a host's cron job does. Returns the exit code. */
    public function runCron(): int
    {
        $command = array_merge([PHP_BINARY], $this->phpSettings(), [$this->root . '/public/cron.php']);
        $log     = dirname($this->root) . '/cron-output.log';
        $process = proc_open($command, [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $this->root);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not run cron.php.');
        }

        return proc_close($process);
    }

    // -----------------------------------------------------------------------
    // Looking inside
    // -----------------------------------------------------------------------

    public function pdo(): PDO
    {
        return $this->pdo ??= $this->server->connect($this->database);
    }

    /** Luster's own database class, pointed at this site. */
    public function luster(): Database
    {
        return new Database($this->config());
    }

    public function config(): Config
    {
        return new Config($this->root . '/config/app.php');
    }

    /**
     * @param array<string, scalar|null> $params
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** @param array<string, scalar|null> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    /**
     * Database failures logged since the last time this was asked. A page can look
     * fine while a failure was caught and logged behind it, so every section reads these.
     *
     * @return list<string>
     */
    public function newDatabaseErrors(): array
    {
        $found = [];

        if (is_file($this->errorLog)) {
            $log                = (string) file_get_contents($this->errorLog);
            $new                = substr($log, $this->errorLogRead);
            $this->errorLogRead = strlen($log);

            foreach (preg_split('/\R/', $new) ?: [] as $line) {
                if (preg_match(self::DATABASE_ERROR, $line) === 1) {
                    $found[] = trim($line);
                }
            }
        }

        foreach ($this->rows('SELECT id, message FROM lstr_error_log WHERE id > :id ORDER BY id', ['id' => $this->errorRowsRead]) as $row) {
            $this->errorRowsRead = (int) $row['id'];
            if (preg_match(self::DATABASE_ERROR, (string) $row['message']) === 1) {
                $found[] = 'lstr_error_log: ' . (string) $row['message'];
            }
        }

        return array_values(array_unique($found));
    }

    // -----------------------------------------------------------------------
    // Small helpers
    // -----------------------------------------------------------------------

    /** @param list<string> $command */
    private static function runOrThrow(array $command): void
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not run: ' . implode(' ', $command));
        }

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('This failed: ' . implode(' ', $command) . "\n" . $output);
        }
    }

    public static function removeFolder(string $folder): void
    {
        if (!is_dir($folder)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($folder);
    }
}
