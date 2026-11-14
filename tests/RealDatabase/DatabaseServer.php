<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use PDO;
use PDOException;
use RuntimeException;

/**
 * The real database server the check runs against.
 *
 * It only ever creates databases called luster_realdb_(random)_(label), and only
 * ever drops the ones it made in this run, so it can't touch anything else on the
 * server.
 */
final class DatabaseServer
{
    private const NAME_START = 'luster_realdb_';

    private readonly string $runId;

    /** @var list<string> */
    private array $created = [];

    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $user,
        public readonly string $password,
    ) {
        $this->runId = bin2hex(random_bytes(3));
    }

    public static function fromEnvironment(): self
    {
        $user     = (string) getenv('LUSTER_REALDB_USER');
        $password = (string) getenv('LUSTER_REALDB_PASS');

        // The installer refuses a blank password, so the check can't work without one.
        if ($user === '' || $password === '') {
            throw new RuntimeException(
                'Set LUSTER_REALDB_USER and LUSTER_REALDB_PASS first (and LUSTER_REALDB_HOST and '
                . 'LUSTER_REALDB_PORT if they are not 127.0.0.1 and 3306). The login needs a '
                . 'password and must be allowed to create databases named luster_realdb_...'
            );
        }

        return new self(
            (string) (getenv('LUSTER_REALDB_HOST') ?: '127.0.0.1'),
            (int) (getenv('LUSTER_REALDB_PORT') ?: 3306),
            $user,
            $password,
        );
    }

    /** A database server in a container can take a minute to start accepting logins. */
    public function waitUntilReady(int $seconds = 180): void
    {
        $giveUpAt = time() + $seconds;

        while (true) {
            try {
                $this->connect()->query('SELECT 1');
                return;
            } catch (PDOException $e) {
                if (time() >= $giveUpAt) {
                    throw new RuntimeException('The database server never became ready: ' . $e->getMessage(), 0, $e);
                }
                sleep(2);
            }
        }
    }

    /** The name is only ever built here, from a fixed start, random hex and a label we chose. */
    public function createDatabase(string $label): string
    {
        $name = self::NAME_START . $this->runId . '_' . preg_replace('/[^a-z0-9]/', '', strtolower($label));
        $this->connect()->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->created[] = $name;

        return $name;
    }

    /**
     * A new connection. $class can be a PDO subclass, for a check that has to do
     * something at an exact point in the code it runs (HookedPdo).
     *
     * @param class-string<PDO> $class
     */
    public function connect(string $database = '', string $class = PDO::class): PDO
    {
        $dsn = "mysql:host={$this->host};port={$this->port};charset=utf8mb4";
        if ($database !== '') {
            $dsn .= ";dbname={$database}";
        }

        return new $class($dsn, $this->user, $this->password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    public function dropDatabases(): void
    {
        $pdo = $this->connect();
        foreach ($this->created as $name) {
            $pdo->exec("DROP DATABASE IF EXISTS `{$name}`");
        }
        $this->created = [];
    }

    /** 0 means `Members` and `members` are two different tables on this server. */
    public function capitalsRule(): int
    {
        return (int) $this->connect()->query('SELECT @@lower_case_table_names')->fetchColumn();
    }

    public function describe(): string
    {
        $row = $this->connect()->query('SELECT VERSION() AS version, @@sql_mode AS mode')->fetch();

        return sprintf(
            '%s, lower_case_table_names = %d, sql_mode = %s',
            (string) $row['version'],
            $this->capitalsRule(),
            (string) $row['mode'],
        );
    }
}
