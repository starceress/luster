<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\ExpectedFailure;
use PHPUnit\Framework\TestCase;

/**
 * ExpectedFailure keeps the warning of one call quiet and nothing else, and
 * Luster's own PHP has no @ operator left for it to replace.
 */
final class ExpectedFailureTest extends TestCase
{
    /** @var list<string> warnings that reached the handler set by the test */
    private array $seen = [];

    protected function setUp(): void
    {
        $this->seen = [];
        set_error_handler(function (int $errno, string $errstr): bool {
            $this->seen[] = $errstr;
            return true;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    public function testTheCallsOwnAnswerComesBack(): void
    {
        self::assertSame(42, ExpectedFailure::run(static fn (): int => 42));
        self::assertSame([], $this->seen);
    }

    public function testAFailingCallSaysSoWithoutAWarning(): void
    {
        $missing = sys_get_temp_dir() . '/luster_expected_failure_' . bin2hex(random_bytes(6));

        self::assertFalse(ExpectedFailure::run(static fn (): bool => unlink($missing)));
        self::assertFalse(ExpectedFailure::run(static fn (): mixed => unserialize('not serialized', ['allowed_classes' => false])));
        self::assertSame([], $this->seen, 'neither warning reached the handler from before');
    }

    public function testTheHandlerFromBeforeIsBackAfterwards(): void
    {
        ExpectedFailure::run(static fn (): bool => trigger_error('inside', E_USER_WARNING));
        trigger_error('after', E_USER_WARNING);

        self::assertSame(['after'], $this->seen);
    }

    public function testAThrowStillReachesTheCallerAndTheHandlerIsBack(): void
    {
        try {
            ExpectedFailure::run(static function (): never {
                throw new \RuntimeException('boom');
            });
            self::fail('the exception should have come through');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        trigger_error('after the throw', E_USER_WARNING);
        self::assertSame(['after the throw'], $this->seen);
    }

    public function testLustersOwnPhpHasNoAtOperator(): void
    {
        $root  = dirname(__DIR__, 2);
        $files = glob($root . '/*.php') ?: [];
        foreach (['src', 'public', 'install', 'templates'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        $found = [];
        foreach ($files as $path) {
            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if ($token === '@') {
                    $found[] = substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', $root)) + 1);
                    break;
                }
            }
        }

        self::assertGreaterThan(500, count($files), 'the walk found Luster\'s PHP files');
        self::assertSame([], $found, 'use ExpectedFailure::run() instead of @');
    }
}
