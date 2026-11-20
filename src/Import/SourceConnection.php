<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 How the import wizard reaches an old script's database: the host and port from the
 Connect step, and the one connection every database importer opens with them.
*/

declare(strict_types=1);

namespace Luster\Import;

use PDO;
use RuntimeException;

/**
 * The port is 3306 unless the owner gives another one. Old scripts' configs often carry
 * it on the end of the host instead ("localhost:3307", the way mysql_connect() took it),
 * so a host written like that gives its port too. Credentials saved in a session from
 * before the Port box have no port, which is 3306.
 *
 * On Linux, PDO reads "localhost" as "use the socket file" and never looks at the port,
 * so "localhost" with another port connects over the network to this machine
 * (127.0.0.1) instead: otherwise the port would be quietly ignored, reaching the usual
 * server or none. Luster's own login (a same-database import, marked 'same_database')
 * connects exactly the way Luster does in Database::connect(), so it reaches Luster's
 * own server.
 */
final class SourceConnection
{
    public const DEFAULT_PORT = 3306;

    /**
     * A host with a port on the end: one colon, then digits. An IPv6 address has more
     * than one colon, so it never matches.
     */
    public const HOST_WITH_PORT = '/^([^:]+):([0-9]+)$/';

    public const PORT_RANGE = 'The port must be a number from 1 to 65535.';

    /**
     * The host and port from the Connect step's Host and Port boxes. A blank Port box
     * is 3306.
     *
     * @return array{0: string, 1: int, 2: ?string} the host, the port, and what's wrong
     *                                             with them (null when nothing is)
     */
    public static function hostAndPort(string $host, string $port): array
    {
        $host = trim($host);
        $port = trim($port);

        if (preg_match(self::HOST_WITH_PORT, $host, $m) === 1) {
            $fromHost = self::portNumber($m[2]);
            $fromBox  = $port === '' ? $fromHost : self::portNumber($port);
            if ($fromHost === null || $fromBox === null) {
                return [$m[1], self::DEFAULT_PORT, self::PORT_RANGE];
            }
            if ($fromBox !== $fromHost) {
                return [$m[1], $fromBox, "The host ends in :{$fromHost} but the Port box says {$fromBox}. Keep just one of them."];
            }

            return [$m[1], $fromHost, null];
        }

        if ($port === '') {
            return [$host, self::DEFAULT_PORT, null];
        }

        $number = self::portNumber($port);

        return $number === null
            ? [$host, self::DEFAULT_PORT, self::PORT_RANGE]
            : [$host, $number, null];
    }

    /**
     * The host the way people write it: with ":port" on the end when it isn't 3306,
     * which is also how Enthusiast saves a listing's server.
     *
     * @param array<string, mixed> $credentials
     */
    public static function label(array $credentials): string
    {
        $host = (string) ($credentials['host'] ?? '');
        $port = self::portOf($credentials);

        return ($host === '' || $port === self::DEFAULT_PORT) ? $host : $host . ':' . $port;
    }

    /**
     * @param array<string, mixed> $credentials host, port, name, and 'same_database' for
     *                                          Luster's own login
     * @throws RuntimeException when the host, database name or port can't go in a DSN
     */
    public static function dsn(array $credentials): string
    {
        $host = (string) ($credentials['host'] ?? '');
        $name = (string) ($credentials['name'] ?? '');
        $port = self::portOf($credentials);

        // A semicolon would start another DSN setting.
        if (str_contains($host, ';') || str_contains($name, ';')) {
            throw new RuntimeException("The database host and name can't have a semicolon in them.");
        }
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException(self::PORT_RANGE);
        }

        // "localhost" would mean the socket file, which has no port (see the class notes).
        if ($port !== self::DEFAULT_PORT && strtolower($host) === 'localhost' && ($credentials['same_database'] ?? false) !== true) {
            $host = '127.0.0.1';
        }

        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);
    }

    /**
     * Opens the old script's database.
     *
     * @param array<string, mixed> $credentials host, port, name, user, pass
     */
    public static function open(array $credentials): PDO
    {
        return new PDO(self::dsn($credentials), (string) ($credentials['user'] ?? ''), (string) ($credentials['pass'] ?? ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    /** Digits only, 1 to 65535; anything else is null. */
    private static function portNumber(string $port): ?int
    {
        if ($port === '' || strlen($port) > 5 || !ctype_digit($port)) {
            return null;
        }
        $number = (int) $port;

        return $number >= 1 && $number <= 65535 ? $number : null;
    }

    /**
     * The saved port: 3306 when there's none, 0 (refused by dsn()) when it isn't a number.
     *
     * @param array<string, mixed> $credentials
     */
    private static function portOf(array $credentials): int
    {
        $port = $credentials['port'] ?? null;
        if ($port === null || $port === '') {
            return self::DEFAULT_PORT;
        }
        if (is_int($port)) {
            return $port;
        }

        return self::portNumber((string) $port) ?? 0;
    }
}
