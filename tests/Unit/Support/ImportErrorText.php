<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

/**
 * How an import's results describe an exception that isn't Luster's own words
 * (ImportError::detail()): a kind of error and a new reference to PHP's error log
 * each time. Tests compare the words with the reference blanked out.
 */
final class ImportErrorText
{
    /** A database error the test made happen (TracingPdo), as the results describe it. */
    public const DATABASE = "a database error; reference XXXXXX in your server's PHP error log";

    /** What plant() makes a real-looking server error say: a database, a user, a host and a path. */
    public const SERVER_MESSAGE = "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'secret_db.members' doesn't exist "
        . '(secret_user@secret-host.example, C:/secret/folder/luster/src/x.php)';

    /**
     * SERVER_MESSAGE's details with no quotes, for a SQLite trigger's RAISE(ABORT, '...'):
     * a failure when a prepared statement runs, which plant() can't make.
     */
    public const TRIGGER_MESSAGE = 'secret_db.members is gone (secret_user@secret-host.example, C:/secret/folder/luster/src/x.php)';

    /** How the results describe plant()'s error, up to its reference. */
    public const PLANTED = 'a database error, SQLSTATE 42S02, error 1146; reference ';

    /** The parts of SERVER_MESSAGE that must never reach an import's results. */
    private const SERVER_DETAILS = ['secret_db', 'secret_user', 'secret-host', 'C:/secret', 'luster/src'];

    /** Makes every statement matching $failOn fail on $pdo with SERVER_MESSAGE, as a real server's error would. */
    public static function plant(TracingPdo $pdo, string $failOn): void
    {
        $pdo->failOn        = $failOn;
        $pdo->failMessage   = self::SERVER_MESSAGE;
        $pdo->failErrorInfo = ['42S02', 1146, "Table 'secret_db.members' doesn't exist"];
    }

    /** @return list<string> The parts of SERVER_MESSAGE in $text: none, for an import's results. */
    public static function serverDetailsIn(string $text): array
    {
        return array_values(array_filter(self::SERVER_DETAILS, static fn(string $detail): bool => str_contains($text, $detail)));
    }

    /**
     * $text (or each string in it) with every log reference made XXXXXX.
     *
     * @template T of string|array
     * @param T $text
     * @return T
     */
    public static function blanked(string|array $text): string|array
    {
        if (is_array($text)) {
            return array_map(static fn(mixed $one): mixed => is_string($one) || is_array($one) ? self::blanked($one) : $one, $text);
        }

        return (string) preg_replace("/reference [0-9A-F]{6} in your server's PHP error log/", "reference XXXXXX in your server's PHP error log", $text);
    }
}
