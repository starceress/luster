<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Reads a legacy fanlisting script's config.php as plain text and
 extracts database credentials via regex. The file is never
 require()'d or eval()'d -- only string matching is used. Covers
 variable naming conventions from Enthusiast, Listing Admin,
 FanUpdate and CodeSort, define() constants, and the
 return [...] array Fanatically's config.php is, so the import
 wizard can pre-fill the connection form automatically.
*/

declare(strict_types=1);

namespace Luster\Import;
final class LegacyConfigReader
{
    /** Refuse files larger than this; config.php files are always tiny. */
    private const MAX_FILE_BYTES = 1_048_576; // 1 MB

    /**
     * One value: a single- or double-quoted string (escapes included), or a whole number
     * (Fanatically writes 'db_port' => 3306).
     */
    private const VALUE = '(\'(?:[^\'\\\\]|\\\\[\s\S])*\'|"(?:[^"\\\\]|\\\\[\s\S])*"|[0-9]+)';

    /**
     * Parse $filePath and return recognised credential fields.
     * Each value is the first non-empty value matched in the file, or null.
     *
     * A port can come on its own (Fanatically's db_port) or on the end of the host the
     * way old scripts' configs carry it ("localhost:3307"); the host then comes back
     * without it.
     *
     * @return array{host: string|null, port: string|null, name: string|null, user: string|null, pass: string|null, prefix: string|null}
     * @throws \RuntimeException when the file cannot be read or is too large.
     */
    public static function parse(string $filePath): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new \RuntimeException('File not found or not readable.');
        }

        $size = filesize($filePath);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            throw new \RuntimeException('File is too large (max 1 MB).');
        }

        $content = file_get_contents($filePath, false, null, 0, self::MAX_FILE_BYTES);
        if ($content === false) {
            throw new \RuntimeException('Could not read the file.');
        }
        $content = self::codeOnly($content);

        $host = self::first($content,
            ['db_server', 'db_host'],
            ['DB_SERVER', 'DB_HOST']);
        $port = self::first($content,
            ['db_port'],
            ['DB_PORT']);

        if ($host !== null && $port === null && preg_match(SourceConnection::HOST_WITH_PORT, $host, $m) === 1) {
            [$host, $port] = [$m[1], $m[2]];
        }

        return [
            'host'   => $host,
            'port'   => $port,
            'name'   => self::first($content,
                ['db_database', 'db_name', 'database'],
                ['DB_DATABASE', 'DB_NAME']),
            'user'   => self::first($content,
                ['db_user', 'db_username'],
                ['DB_USER', 'DB_USERNAME']),
            'pass'   => self::first($content,
                ['db_password', 'db_pass'],
                ['DB_PASSWORD', 'DB_PASS']),
            'prefix' => self::first($content,
                ['table_prefix', 'db_prefix', 'tbl_prefix'],
                ['TABLE_PREFIX', 'DB_PREFIX']),
        ];
    }

    /**
     * The file without its comments and anything outside <?php ... ?>, so an old setting
     * kept in a comment ("// before the move: 'db_host' => 'old.example.test',") is never
     * read. PHP's own tokenizer finds them: it splits the text into PHP's pieces without
     * running anything, and knows a // inside a quoted address isn't a comment. Each
     * piece taken out leaves its line breaks, so settings stay at the start of their lines.
     *
     * @throws \RuntimeException when this server's PHP has no tokenizer
     */
    private static function codeOnly(string $content): string
    {
        if (!function_exists('token_get_all')) {
            throw new \RuntimeException("Detect needs PHP's tokenizer, which this server doesn't have. Type the details in instead.");
        }

        $code = '';
        foreach (token_get_all($content) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) {
                $code .= ' ' . str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    /**
     * Tries each name in order as a variable, then as a constant, then as an array key;
     * returns the first non-empty value found.
     *
     * @param list<string> $names  PHP variable names (without the leading $), also the array keys
     * @param list<string> $consts PHP constant names for define() calls
     */
    private static function first(string $content, array $names, array $consts): ?string
    {
        foreach ($names as $name) {
            if (($v = self::matchVar($content, $name)) !== null) {
                return $v;
            }
        }
        foreach ($consts as $name) {
            if (($v = self::matchConst($content, $name)) !== null) {
                return $v;
            }
        }
        foreach ($names as $name) {
            if (($v = self::matchKey($content, $name)) !== null) {
                return $v;
            }
        }
        return null;
    }

    /**
     * Matches  $varname = 'value';  or  $varname = "value";
     * anchored to the start of a line so e.g. $db_name_extra won't match $db_name.
     */
    private static function matchVar(string $content, string $var): ?string
    {
        // (?![a-zA-Z0-9_]) prevents $db_user from matching $db_username.
        $pat = '/^\s*\$' . preg_quote($var, '/') . '(?![a-zA-Z0-9_])\s*=\s*' . self::VALUE . '(?=\s*;)/m';

        return preg_match($pat, $content, $m) === 1 ? self::value($m[1]) : null;
    }

    /**
     * Matches  define('CONSTNAME', 'value');
     * Case-insensitive on the define() call itself.
     */
    private static function matchConst(string $content, string $const): ?string
    {
        $pat = '/define\s*\(\s*[\'"]' . preg_quote($const, '/') . '[\'"]\s*,\s*' . self::VALUE . '\s*\)/i';

        return preg_match($pat, $content, $m) === 1 ? self::value($m[1]) : null;
    }

    /**
     * Matches  'keyname' => 'value',  inside an array, the way Fanatically's config.php
     * returns its settings. The key starts a line or follows [ ( or a comma, and its
     * quotes come right before and after the name, so 'la_db_host' isn't 'db_host'.
     */
    private static function matchKey(string $content, string $key): ?string
    {
        $pat = '/(?:^|[\[(,])\s*([\'"])' . preg_quote($key, '/') . '\1\s*=>\s*' . self::VALUE . '(?=\s*[,\])])/m';

        return preg_match($pat, $content, $m) === 1 ? self::value($m[2]) : null;
    }

    /**
     * What PHP makes of one matched value, or null when it's empty or can't be known
     * without running the file (a double-quoted string that puts a variable in).
     */
    private static function value(string $literal): ?string
    {
        if ($literal === '') {
            return null;
        }

        $quote = $literal[0];
        if ($quote !== "'" && $quote !== '"') {
            return $literal; // a whole number
        }

        $inner = substr($literal, 1, -1);

        if ($quote === "'") {
            // Single quotes only know \' and \\.
            $val = (string) preg_replace('/\\\\([\'\\\\])/', '$1', $inner);
        } else {
            // A $ that isn't escaped puts a variable in, so the value isn't in the file.
            if (preg_match('/(?<!\\\\)(?:\\\\\\\\)*\$[A-Za-z_{]/', $inner) === 1) {
                return null;
            }
            $val = self::doubleQuoted($inner);
            if ($val === null) {
                return null;
            }
        }

        return $val !== '' ? $val : null;
    }

    /**
     * A double-quoted string's escapes, the way PHP reads them: \n \t \r \v \e \f \\ \$ \",
     * octal (\101, up to three digits, past \377 wraps as PHP's does), hex (\x41, one or
     * two digits) and \u{1F600}. Any other backslash stays as it is, as in PHP. Null when
     * PHP couldn't read it at all (a \u{...} that isn't a character).
     */
    private static function doubleQuoted(string $inner): ?string
    {
        $broken = false;
        $val    = preg_replace_callback(
            '/\\\\(?:([ntrvef\\\\$"])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\})/',
            static function (array $m) use (&$broken): string {
                if (($m[1] ?? '') !== '') {
                    return match ($m[1]) {
                        'n'     => "\n",
                        't'     => "\t",
                        'r'     => "\r",
                        'v'     => "\v",
                        'e'     => "\e",
                        'f'     => "\f",
                        default => $m[1],
                    };
                }
                if (($m[2] ?? '') !== '') {
                    return chr(octdec($m[2]) & 0xFF);
                }
                if (($m[3] ?? '') !== '') {
                    return chr(hexdec($m[3]));
                }
                $hex  = ltrim($m[4], '0') ?: '0';
                $char = strlen($hex) <= 6 ? mb_chr((int) hexdec($hex), 'UTF-8') : false;
                if ($char === false) {
                    $broken = true;
                    return '';
                }
                return $char;
            },
            $inner
        );

        return ($broken || $val === null) ? null : $val;
    }
}
