<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 How an import turns an exception into words for its results. Luster's own messages
 (SafeMessage) come through as they are. Anything else (a database, file or library
 error) is described, not quoted: its text can name a database user, a host, a
 database or a full server path, and an import's report can be saved, downloaded and
 shared. The full message goes to PHP's error log, under a short reference that the
 description gives, so it can still be found.
*/

declare(strict_types=1);

namespace Luster\Import;

final class ImportError
{
    /**
     * The database server's own error numbers that have plain words of their own:
     * mostly the ones the Connect step meets. Any other number is "a database error".
     */
    private const DATABASE_WORDS = [
        1044 => "the database doesn't exist, or that user can't open it",
        1045 => 'the database refused the user name or password',
        1049 => "the database doesn't exist, or that user can't open it",
        1130 => "the database server doesn't take connections from this server",
        2002 => "Luster couldn't reach the database server at that host and port",
        2003 => "Luster couldn't reach the database server at that host and port",
        2005 => "Luster couldn't reach the database server at that host and port",
        2006 => 'the database server stopped answering',
        2013 => 'the database server stopped answering',
    ];

    /**
     * The words an import's results show for $e: a SafeMessage's own message (then,
     * if it wraps another exception, that one's detail in brackets, by this same
     * rule), or a description of anything else with a reference to its full message
     * in PHP's error log. Always a phrase that reads on after "Could not read
     * members: " or inside brackets.
     */
    public static function detail(\Throwable $e): string
    {
        if ($e instanceof SafeMessage) {
            $words    = $e->getMessage();
            $previous = $e->getPrevious();

            return $previous === null ? $words : self::withDetail($words, self::detail($previous));
        }

        $reference = self::log($e);

        return self::kind($e) . "; reference {$reference} in your server's PHP error log";
    }

    /**
     * detail() as a message of its own (the Connect step's answer, the import page's
     * error line): the same words, starting with a capital letter.
     */
    public static function message(\Throwable $e): string
    {
        return ucfirst(self::detail($e));
    }

    /** What kind of trouble it was, in words that never quote the exception's message. */
    private static function kind(\Throwable $e): string
    {
        if (!$e instanceof \PDOException) {
            return 'an unexpected error';
        }

        $info   = is_array($e->errorInfo) ? $e->errorInfo : [];
        $state  = isset($info[0]) && is_string($info[0]) && preg_match('/^[0-9A-Z]{5}$/', $info[0]) === 1 ? $info[0] : null;
        $number = isset($info[1]) && is_int($info[1]) ? $info[1] : null;

        if ($number !== null && isset(self::DATABASE_WORDS[$number])) {
            return self::DATABASE_WORDS[$number];
        }
        $parts = array_filter([$state !== null ? "SQLSTATE {$state}" : null, $number !== null ? "error {$number}" : null]);

        return $parts === [] ? 'a database error' : 'a database error, ' . implode(', ', $parts);
    }

    /**
     * Writes the whole exception, and every one it wraps, to PHP's error log under a
     * new reference, and gives the reference. PHP's error log is a file, so this never
     * touches the import's database connection. No connection's password is ever in
     * an exception Luster gets (PDO leaves it out), so none can reach the log.
     */
    private static function log(\Throwable $e): string
    {
        $reference = strtoupper(bin2hex(random_bytes(3)));
        $line      = "[Luster] Import error {$reference}: ";
        $parts     = [];
        for ($at = $e; $at !== null; $at = $at->getPrevious()) {
            $parts[] = $at::class . ': ' . $at->getMessage() . ' at ' . $at->getFile() . ':' . $at->getLine();
        }
        error_log($line . implode(' | caused by ', $parts));

        return $reference;
    }

    /**
     * Luster's words with another exception's detail in brackets: before a closing
     * full stop, so the sentence still ends with it.
     */
    private static function withDetail(string $words, string $detail): string
    {
        return str_ends_with($words, '.')
            ? substr($words, 0, -1) . " ({$detail})."
            : "{$words} ({$detail})";
    }
}
