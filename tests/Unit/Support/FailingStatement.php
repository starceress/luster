<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use PDOException;
use PDOStatement;

/**
 * A statement class (PDO::ATTR_STATEMENT_CLASS) that fails one execute(), for code that
 * prepares a statement once and runs it many times: TracingPdo can only fail the
 * prepare. Set $startsWith to the statement's SQL start and $failAt to which run of it
 * fails (1 = the first); reset() before each test.
 */
final class FailingStatement extends PDOStatement
{
    /** Which statements count: their SQL starts with this. */
    public static string $startsWith = '';

    /** Which run of them throws (1 = the first). Null: none. */
    public static ?int $failAt = null;

    /** How many runs of them there have been. */
    public static int $runs = 0;

    protected function __construct()
    {
    }

    public static function reset(): void
    {
        self::$startsWith = '';
        self::$failAt     = null;
        self::$runs       = 0;
    }

    public function execute(?array $params = null): bool
    {
        if (self::$startsWith !== '' && str_starts_with($this->queryString, self::$startsWith)) {
            self::$runs++;
            if (self::$runs === self::$failAt) {
                throw new PDOException('Simulated failure for run ' . self::$runs . ' of: ' . self::$startsWith);
            }
        }
        return parent::execute($params);
    }
}
