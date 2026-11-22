<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\LinkChecker;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * LinkChecker's real curl transfer against a real local web server. The fakes
 * in LinkCheckerDeadlineTest stand in for this transfer, so these tests make
 * sure it really answers the way they assume: a page that stalls partway comes
 * back with its code, the part that arrived and "timed out", and stopping at the
 * body cap is not a timeout.
 *
 * The transfer is called directly (through reflection, as LinkCheckerTest does
 * for other private helpers) because everything above it rightly refuses a
 * loopback address. Each test gets its own server: PHP's built-in server
 * answers one request at a time, and /stall keeps it busy for 5 seconds.
 */
final class LinkCheckerCurlTransferTest extends TestCase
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
        $this->log  = (string) tempnam(sys_get_temp_dir(), 'lstr-lc-');

        $process = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-S', '127.0.0.1:' . $this->port, __DIR__ . '/Support/link-checker-test-site.php'],
            [1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the test web server.');
        }
        $this->server = $process;

        $this->waitForServer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;

        if ($this->log !== '' && is_file($this->log)) {
            unlink($this->log);
        }
    }

    public function testAWholePageArrivesWithoutATimeout(): void
    {
        [$code, $body, $location, $timedOut] = $this->transfer('/whole', 5000);

        self::assertSame(200, $code);
        self::assertStringContainsString('owner.test', $body);
        self::assertNull($location);
        self::assertFalse($timedOut);
    }

    public function testAPageThatStallsComesBackWithWhatArrivedAndTimedOut(): void
    {
        $started = microtime(true);

        [$code, $body, , $timedOut] = $this->transfer('/stall', 500);

        self::assertSame(200, $code, 'the headers had arrived');
        self::assertStringContainsString('Our affiliates:', $body);
        self::assertStringNotContainsString('owner.test', $body, 'the backlink never arrived');
        self::assertTrue($timedOut);
        self::assertLessThan(3.0, microtime(true) - $started, 'it stopped at the timeout, not when the page ended');
    }

    public function testStoppingAtTheBodyCapIsNotATimeout(): void
    {
        [$code, $body, , $timedOut] = $this->transfer('/big', 5000);

        self::assertSame(200, $code);
        self::assertSame(262144, strlen($body));
        self::assertFalse($timedOut);
    }

    /** @return array{int, string, ?string, bool} */
    private function transfer(string $path, int $timeoutMs): array
    {
        $method = new ReflectionMethod(LinkChecker::class, 'curlTransfer');
        $method->setAccessible(true);

        return $method->invoke(null, 'http://fan.test:' . $this->port . $path, 'fan.test', ['127.0.0.1'], $timeoutMs);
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
            $curl = curl_init('http://127.0.0.1:' . $this->port . '/whole');
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2]);
            $answered = curl_exec($curl) !== false;
            curl_close($curl);
            if ($answered) {
                return;
            }
            usleep(100_000);
        }

        throw new RuntimeException('The test web server never started.');
    }
}
