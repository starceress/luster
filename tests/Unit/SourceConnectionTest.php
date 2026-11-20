<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\CodeSortImportSource;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\FanaticallyImportSource;
use Luster\Import\FanUpdateImportSource;
use Luster\Import\ImportSourceInterface;
use Luster\Import\ListingAdminImportSource;
use Luster\Import\SourceConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The host and port the import wizard connects with, and the one connection every
 * database importer opens. Nothing here reaches a real server: a refused port or name
 * is refused before PDO is asked to connect.
 */
final class SourceConnectionTest extends TestCase
{
    /** @return array<string, array{string, string, string, int, ?string}> */
    public static function boxes(): array
    {
        $range = SourceConnection::PORT_RANGE;

        return [
            'blank port is 3306'                => ['localhost', '', 'localhost', 3306, null],
            'a port'                            => ['localhost', '3307', 'localhost', 3307, null],
            'spaces around both'                => ['  db.example.test ', ' 3310 ', 'db.example.test', 3310, null],
            'the highest port'                  => ['localhost', '65535', 'localhost', 65535, null],
            'zero'                              => ['localhost', '0', 'localhost', 3306, $range],
            'too high'                          => ['localhost', '65536', 'localhost', 3306, $range],
            'not a number'                      => ['localhost', 'abc', 'localhost', 3306, $range],
            'negative'                          => ['localhost', '-1', 'localhost', 3306, $range],
            'a decimal'                         => ['localhost', '3307.5', 'localhost', 3306, $range],
            'port on the end of the host'       => ['localhost:3307', '', 'localhost', 3307, null],
            'port in both, the same'            => ['localhost:3307', '3307', 'localhost', 3307, null],
            'port in both, different'           => ['localhost:3307', '3308', 'localhost', 3308, 'The host ends in :3307 but the Port box says 3308. Keep just one of them.'],
            'impossible port on the host'       => ['localhost:99999', '', 'localhost', 3306, $range],
            'port on the host, junk in the box' => ['localhost:3307', 'x', 'localhost', 3306, $range],
            'an IPv6 address stays whole'       => ['::1', '', '::1', 3306, null],
            'a bracketed IPv6 address'          => ['[::1]', '3307', '[::1]', 3307, null],
            'a colon with no port'              => ['localhost:', '', 'localhost:', 3306, null],
        ];
    }

    #[DataProvider('boxes')]
    public function testTheHostAndPortBoxes(string $host, string $port, string $wantHost, int $wantPort, ?string $wantError): void
    {
        self::assertSame([$wantHost, $wantPort, $wantError], SourceConnection::hostAndPort($host, $port));
    }

    public function testTheLabelShowsAPortOnlyWhenItIsntTheUsualOne(): void
    {
        self::assertSame('db.example.test', SourceConnection::label(['host' => 'db.example.test']));
        self::assertSame('db.example.test', SourceConnection::label(['host' => 'db.example.test', 'port' => 3306]));
        self::assertSame('db.example.test:3307', SourceConnection::label(['host' => 'db.example.test', 'port' => 3307]));
        self::assertSame('db.example.test:3307', SourceConnection::label(['host' => 'db.example.test', 'port' => '3307']));
        self::assertSame('', SourceConnection::label(['port' => 3307]), 'no host, nothing to show');
    }

    public function testTheDsnHasThePort(): void
    {
        self::assertSame(
            'mysql:host=db.example.test;port=3307;dbname=old_fans;charset=utf8mb4',
            SourceConnection::dsn(['host' => 'db.example.test', 'port' => 3307, 'name' => 'old_fans'])
        );
        // Saved in a session from before the Port box: no port is the usual one.
        self::assertSame(
            'mysql:host=localhost;port=3306;dbname=old_fans;charset=utf8mb4',
            SourceConnection::dsn(['host' => 'localhost', 'name' => 'old_fans'])
        );
        self::assertSame(
            'mysql:host=db.example.test;port=3310;dbname=old_fans;charset=utf8mb4',
            SourceConnection::dsn(['host' => 'db.example.test', 'port' => '3310', 'name' => 'old_fans'])
        );
    }

    /**
     * On Linux PDO takes "localhost" to mean the socket file, which has no port, so
     * another port goes over the network to this machine instead.
     */
    public function testLocalhostOnAnotherPortGoesOverTheNetwork(): void
    {
        self::assertSame(
            'mysql:host=127.0.0.1;port=3307;dbname=old_fans;charset=utf8mb4',
            SourceConnection::dsn(['host' => 'localhost', 'port' => 3307, 'name' => 'old_fans'])
        );
        self::assertSame(
            'mysql:host=127.0.0.1;port=3307;dbname=old_fans;charset=utf8mb4',
            SourceConnection::dsn(['host' => 'LocalHost', 'port' => 3307, 'name' => 'old_fans'])
        );
        // The usual port keeps "localhost", the way every script before connected.
        self::assertSame(
            'mysql:host=localhost;port=3306;dbname=old_fans;charset=utf8mb4',
            SourceConnection::dsn(['host' => 'localhost', 'name' => 'old_fans'])
        );
        // Luster's own login connects the way Luster does (Database::connect()).
        self::assertSame(
            'mysql:host=localhost;port=3307;dbname=luster_db;charset=utf8mb4',
            SourceConnection::dsn(['host' => 'localhost', 'port' => 3307, 'name' => 'luster_db', 'same_database' => true])
        );
        // Only a real true counts.
        self::assertSame(
            'mysql:host=127.0.0.1;port=3307;dbname=old_fans;charset=utf8mb4',
            SourceConnection::dsn(['host' => 'localhost', 'port' => 3307, 'name' => 'old_fans', 'same_database' => '1'])
        );
        // The label keeps what was typed.
        self::assertSame('localhost:3307', SourceConnection::label(['host' => 'localhost', 'port' => 3307]));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedDsns(): array
    {
        $semicolon = "The database host and name can't have a semicolon in them.";

        return [
            'port zero'             => [['host' => 'localhost', 'port' => 0, 'name' => 'x'], SourceConnection::PORT_RANGE],
            'port too high'         => [['host' => 'localhost', 'port' => 70000, 'name' => 'x'], SourceConnection::PORT_RANGE],
            'port not a number'     => [['host' => 'localhost', 'port' => 'abc', 'name' => 'x'], SourceConnection::PORT_RANGE],
            'semicolon in the host' => [['host' => 'localhost;port=1', 'name' => 'x'], $semicolon],
            'semicolon in the name' => [['host' => 'localhost', 'name' => 'x;unix_socket=/tmp/x'], $semicolon],
        ];
    }

    /** @param array<string, mixed> $credentials */
    #[DataProvider('refusedDsns')]
    public function testADsnThatCantWorkIsRefused(array $credentials, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        SourceConnection::dsn($credentials);
    }

    /** @return array<string, array{ImportSourceInterface}> */
    public static function databaseImporters(): array
    {
        return [
            'Enthusiast'    => [new EnthusiastImportSource()],
            'Listing Admin' => [new ListingAdminImportSource()],
            'Fanatically'   => [new FanaticallyImportSource()],
            'FanUpdate'     => [new FanUpdateImportSource()],
            'CodeSort'      => [new CodeSortImportSource()],
        ];
    }

    /**
     * Each importer opens through SourceConnection, so the port it's given is the one it
     * uses: an impossible one is refused there, before anything tries to connect.
     */
    #[DataProvider('databaseImporters')]
    public function testEveryDatabaseImporterOpensWithThePortItsGiven(ImportSourceInterface $adapter): void
    {
        $credentials = ['host' => '127.0.0.1', 'port' => 70000, 'name' => 'old_fans', 'user' => 'fan', 'pass' => 'secret'];

        self::assertSame(SourceConnection::PORT_RANGE, $adapter->testConnection($credentials));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(SourceConnection::PORT_RANGE);
        $adapter->openConnection($credentials);
    }
}
