<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\GuardedFetch;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * GuardedFetch's real cURL transfer against a real local web server. The fakes in
 * GuardedFetchTest stand in for this transfer, so these make sure it really
 * answers the way they assume: the timeout is kept, the cap is counted after gzip
 * is unpacked, a body over it comes back empty and flagged, headers go out and
 * come back, and a redirect isn't followed by cURL itself.
 *
 * The transfer is called directly (through reflection, as LinkCheckerCurlTransferTest
 * does) because GuardedFetch::get() rightly refuses a loopback address. The request
 * names a made-up host and pins it to 127.0.0.1, the way get() pins a real one.
 * Each test gets its own server: PHP's built-in server answers one request at a
 * time, and /stall keeps it busy for 5 seconds.
 */
final class GuardedFetchCurlTransferTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    private string $log = '';

    protected function setUp(): void
    {
        if (!function_exists('curl_init') || !function_exists('proc_open')) {
            self::markTestSkipped('needs curl and proc_open');
        }

        $this->port = self::freePort();
        $this->log  = (string) tempnam(sys_get_temp_dir(), 'lstr-gf-');

        $process = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-d', 'zlib.output_compression=0', '-S', '127.0.0.1:' . $this->port, __DIR__ . '/Support/guarded-fetch-test-site.php'],
            [1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the test web server.');
        }
        $this->server = $process;

        // PHPUnit skips tearDown() when setUp() throws, so a server that never
        // answers is stopped here instead of being left running.
        try {
            $this->waitForServer();
        } catch (\Throwable $e) {
            $this->stopServer();
            throw $e;
        }
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    private function stopServer(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;

        if ($this->log !== '' && is_file($this->log)) {
            unlink($this->log);
        }
        $this->log = '';
    }

    public function testHeadersGoOutAndComeBack(): void
    {
        $response = $this->transfer('/echo', 5000, 100000, ['If-None-Match: "echo-0"']);

        self::assertSame(200, $response['status']);
        self::assertSame(0, $response['error']);
        self::assertFalse($response['too_big']);
        self::assertStringContainsString("UA=Mozilla/5.0 (compatible; LusterTest/1.0)\n", $response['body']);
        self::assertStringContainsString("INM=\"echo-0\"\n", $response['body']);
        self::assertContains('ETag: "echo-1"', $response['headers']);
        self::assertContains('Last-Modified: Sat, 21 Nov 2026 10:02:00 GMT', $response['headers']);
    }

    public function testAStallingServerIsStoppedAtTheTimeout(): void
    {
        $started = microtime(true);

        $response = $this->transfer('/stall', 500, 100000);

        self::assertTrue($response['timed_out']);
        self::assertSame(CURLE_OPERATION_TIMEDOUT, $response['error']);
        self::assertLessThan(3.0, microtime(true) - $started, 'it stopped at the timeout, not when the page ended');
    }

    public function testABodyOverTheCapComesBackEmptyAndFlagged(): void
    {
        $response = $this->transfer('/big', 5000, 100000);

        self::assertTrue($response['too_big']);
        self::assertSame('', $response['body']);
        self::assertFalse($response['timed_out'], 'stopping at the cap is not a timeout');
    }

    public function testGzipIsUnpackedBeforeItIsRead(): void
    {
        $response = $this->transfer('/gzip-small', 5000, 100000);

        self::assertSame(200, $response['status']);
        self::assertSame('unpacked before it was read', $response['body']);
    }

    public function testTheCapCountsUnpackedBytes(): void
    {
        $response = $this->transfer('/gzip-big', 5000, 100000);

        self::assertTrue($response['too_big'], 'about 300 bytes on the wire, 300 KB unpacked');
        self::assertSame('', $response['body']);
    }

    /**
     * A proxy does its own DNS lookup, so going through one would undo the pin.
     * Here the environment names a proxy on a port nobody listens on: if cURL used
     * it, nothing would come back.
     */
    public function testAProxyFromTheEnvironmentIsNotUsed(): void
    {
        $saved = [];
        foreach (['http_proxy', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            $saved[$name] = getenv($name);
        }

        try {
            putenv('no_proxy');
            putenv('NO_PROXY');
            putenv('http_proxy=http://127.0.0.1:' . self::freePort());
            putenv('all_proxy=http://127.0.0.1:' . self::freePort());

            $response = $this->transfer('/echo', 5000, 100000);
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertSame(0, $response['error']);
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('UA=Mozilla/5.0 (compatible; LusterTest/1.0)', $response['body']);
    }

    public function testARedirectIsNotFollowedByCurl(): void
    {
        $response = $this->transfer('/redirect', 5000, 100000);

        self::assertSame(302, $response['status']);
        self::assertSame('moved', $response['body']);
        self::assertContains('Location: /echo', $response['headers']);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, headers: list<string>, body: string, too_big: bool, error: int, timed_out: bool}
     */
    private function transfer(string $path, int $timeoutMs, int $maxBytes, array $headers = []): array
    {
        $method = new ReflectionMethod(GuardedFetch::class, 'curlTransfer');
        $method->setAccessible(true);

        return $method->invoke(null, [
            'url'        => 'http://feeds.test:' . $this->port . $path,
            'resolve'    => 'feeds.test:' . $this->port . ':127.0.0.1',
            'timeout_ms' => $timeoutMs,
            'max_bytes'  => $maxBytes,
            'user_agent' => 'Mozilla/5.0 (compatible; LusterTest/1.0)',
            'headers'    => $headers,
        ]);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new RuntimeException('No free port: ' . $errorMessage);
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function waitForServer(): void
    {
        for ($try = 0; $try < 100; $try++) {
            $curl = curl_init('http://127.0.0.1:' . $this->port . '/echo');
            // No proxy here either: one in the environment would never reach this server.
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2, CURLOPT_PROXY => '']);
            $answered = curl_exec($curl) !== false;
            if ($answered) {
                return;
            }
            usleep(100_000);
        }

        throw new RuntimeException('The test web server never started.');
    }
}
