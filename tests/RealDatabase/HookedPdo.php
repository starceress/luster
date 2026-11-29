<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use PDO;
use PDOStatement;

/**
 * A real connection that calls $beforeStatement with each statement's SQL just
 * before preparing it. That lets a check make a second connection act at an exact
 * point in Luster's code, between a locked read and the write after it, which is
 * the only way to show what a real server does in that gap.
 */
final class HookedPdo extends PDO
{
    public ?\Closure $beforeStatement = null;

    /**
     * The same for query(), on its own so the checks that count prepared statements
     * don't see these too (BackupCheck reads its tables with query()).
     */
    public ?\Closure $beforeQuery = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->beforeStatement !== null) {
            ($this->beforeStatement)($query);
        }

        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->beforeQuery !== null) {
            ($this->beforeQuery)($query);
        }

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
