<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\LegacyConfigReader;
use PHPUnit\Framework\TestCase;

final class LegacyConfigReaderTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/luster_lcr_test_' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmpDir . '/*') ?: []);
        @rmdir($this->tmpDir);
    }

    private function write(string $name, string $content): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $content);
        return $path;
    }

    // -----------------------------------------------------------------------
    // Enthusiast-style config ($db_server, $db_database, $db_user, $db_password)
    // -----------------------------------------------------------------------

    public function testParsesEnthusiastConfig(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_server   = "localhost";
$db_user     = "enth_user";
$db_password = "s3cr3t";
$db_database = "enth_db";
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('localhost',  $result['host']);
        self::assertSame('enth_db',    $result['name']);
        self::assertSame('enth_user',  $result['user']);
        self::assertSame('s3cr3t',     $result['pass']);
        self::assertNull($result['prefix']);
    }

    // -----------------------------------------------------------------------
    // FanUpdate / CodeSort-style config ($db_host, $db_name, $db_pass)
    // -----------------------------------------------------------------------

    public function testParsesFanUpdateConfig(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_host = 'db.example.com';
$db_name = 'fanupdate';
$db_user = 'fuuser';
$db_pass = 'fupass';
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('db.example.com', $result['host']);
        self::assertSame('fanupdate',      $result['name']);
        self::assertSame('fuuser',         $result['user']);
        self::assertSame('fupass',         $result['pass']);
    }

    // -----------------------------------------------------------------------
    // define() constant style
    // -----------------------------------------------------------------------

    public function testParsesDefineConstants(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
define('DB_HOST',     'myhost');
define('DB_NAME',     'mydb');
define('DB_USER',     'myuser');
define('DB_PASSWORD', 'mypass');
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('myhost', $result['host']);
        self::assertSame('mydb',   $result['name']);
        self::assertSame('myuser', $result['user']);
        self::assertSame('mypass', $result['pass']);
    }

    // -----------------------------------------------------------------------
    // Table prefix (Fanatically / WordPress-style)
    // -----------------------------------------------------------------------

    public function testParsesTablePrefix(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_host      = 'localhost';
$db_name      = 'fanatic';
$db_user      = 'root';
$db_pass      = '';
$table_prefix = 'fanatic_';
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('fanatic_', $result['prefix']);
    }

    // -----------------------------------------------------------------------
    // Single vs double quotes
    // -----------------------------------------------------------------------

    public function testSingleAndDoubleQuotesBothWork(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_host = 'single';
$db_name = "double";
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('single', $result['host']);
        self::assertSame('double', $result['name']);
    }

    // -----------------------------------------------------------------------
    // Partial config — some fields absent
    // -----------------------------------------------------------------------

    public function testMissingFieldsAreNull(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_host = 'localhost';
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('localhost', $result['host']);
        self::assertNull($result['port']);
        self::assertNull($result['name']);
        self::assertNull($result['user']);
        self::assertNull($result['pass']);
        self::assertNull($result['prefix']);
    }

    // -----------------------------------------------------------------------
    // Variable name must start at the beginning of the line — no partial matches
    // -----------------------------------------------------------------------

    public function testNoPartialVariableMatch(): void
    {
        // $db_user_extra is NOT in the recognised list.
        // The $db_user pattern must not match it (lookahead blocks the underscore suffix).
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_user_extra = 'wrong';
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertNull($result['user'],
            '$db_user must not partially match $db_user_extra');
    }

    // -----------------------------------------------------------------------
    // Fanatically's config.php: a return [...] array
    // -----------------------------------------------------------------------

    public function testParsesTheConfigFanaticallysInstallerWrites(): void
    {
        // What fanatically_generate_config() (install/finalize.php) writes: addslashes()
        // values in single quotes, and no db_port at all.
        $path = $this->write('config.php', <<<'PHP'
<?php
/**
 * Fanatically Configuration
 * Generated by install wizard on 2026-03-20 03:07:00
 */
return [
    'db_host'        => 'localhost',
    'db_user'        => 'fan_user',
    'db_password'    => 'it\'s a \\ secret',
    'db_name'        => 'fan_db',
    'db_prefix'      => 'fanatic_',
    'base_url'       => 'http://example.test/collective/',
    'admin_username' => 'admin',
];
PHP);

        self::assertSame([
            'host'   => 'localhost',
            'port'   => null,
            'name'   => 'fan_db',
            'user'   => 'fan_user',
            'pass'   => "it's a \\ secret",
            'prefix' => 'fanatic_',
        ], LegacyConfigReader::parse($path));
    }

    public function testReadsAPortAddedToFanaticallysConfigAndNotTheAdapterSettings(): void
    {
        // Laid out like Fanatically's config.sample.php, with its Listing Admin and
        // Enthusiast adapter settings moved first: la_db_host is not db_host.
        $path = $this->write('config.php', <<<'PHP'
<?php
return [
    'la_db_host'   => 'la.example.test',
    'la_db_name'   => 'listing_admin_db',
    'la_db_prefix' => 'fanlisting_',
    'enth_db_host' => 'enth.example.test',

    /** Hostname or IP address of your MySQL/MariaDB server. Usually 'localhost'. */
    'db_host'     => 'db.example.test',

    /** MySQL port. Default is 3306. Change only if your host uses a non-standard port. */
    'db_port'     => 3307,

    'db_user'     => 'fan_user',
    'db_password' => 'fan_pass',
    'db_name'     => 'fan_db',
    'db_prefix'   => 'fanatic_',
];
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('db.example.test', $result['host']);
        self::assertSame('3307', $result['port']);
        self::assertSame('fan_db', $result['name']);
        self::assertSame('fanatic_', $result['prefix']);
    }

    public function testReadsAnArrayOnOneLine(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php return ['db_host' => 'h.example.test', "db_name" => "one_line", 'db_port' => '3308'];
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('h.example.test', $result['host']);
        self::assertSame('one_line', $result['name']);
        self::assertSame('3308', $result['port']);
    }

    public function testACommentedOutKeyIsNotRead(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
return [
    // 'db_port' => 3307,
    # 'db_host' => 'old.example.test',
    'db_name' => 'fan_db',
];
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertNull($result['port']);
        self::assertNull($result['host']);
        self::assertSame('fan_db', $result['name']);
    }

    public function testAnOldSettingKeptInACommentNeverWins(): void
    {
        // Each comment comes before the setting PHP really uses.
        $path = $this->write('config.php', <<<'PHP'
<?php
/*
 * Before the move:
 * 'db_name' => 'old_block',
 * $db_user = 'old_user';
 * define('DB_PASS', 'old_pass');
 */
return [
    // Previous setup, 'db_host' => 'old.example.test',
    # also, 'db_port' => 3399,
    /** 'db_prefix' => 'old_', */ 'db_prefix' => 'fanatic_',
    'db_host' => 'new.example.test',
    'db_name' => 'new_db',
];
$db_user = 'new_user';
define('DB_PASS', 'new_pass');
PHP);

        self::assertSame([
            'host'   => 'new.example.test',
            'port'   => null,
            'name'   => 'new_db',
            'user'   => 'new_user',
            'pass'   => 'new_pass',
            'prefix' => 'fanatic_',
        ], LegacyConfigReader::parse($path));
    }

    public function testCommentMarksInsideAValueAreJustText(): void
    {
        // An address has // in it and a password can have # in it: neither starts a
        // comment, so nothing after them is lost.
        $path = $this->write('config.php', <<<'PHP'
<?php
return [
    'base_url'    => 'http://example.test/collective/',
    'db_password' => 'pa#ss//word',
    'db_host'     => 'db.example.test',
];
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('pa#ss//word', $result['pass']);
        self::assertSame('db.example.test', $result['host']);
    }

    public function testOnlyThePhpPartOfTheFileCounts(): void
    {
        // Text outside PHP's open and close tags is shown as it is, never run.
        $path = $this->write('config.php', <<<'PHP'
$db_host = 'printed.example.test';
<?php
$db_host = 'real.example.test';
?>
$db_name = 'printed_db';
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('real.example.test', $result['host']);
        self::assertNull($result['name']);
    }

    // -----------------------------------------------------------------------
    // Ports
    // -----------------------------------------------------------------------

    public function testAPortOnTheEndOfTheHostComesOffIt(): void
    {
        // Enthusiast has no port setting; mysql_connect() took one after the host.
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_server = 'localhost:3307';
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('localhost', $result['host']);
        self::assertSame('3307', $result['port']);
    }

    public function testAHostIsLeftWholeWhenThePortIsGivenToo(): void
    {
        // The Connect step then says the two don't agree, instead of guessing.
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_host = 'localhost:3307';
$db_port = 3308;
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('localhost:3307', $result['host']);
        self::assertSame('3308', $result['port']);
    }

    public function testParsesADefinedPort(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
define('DB_HOST', 'myhost');
define('DB_PORT', 3309);
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame('myhost', $result['host']);
        self::assertSame('3309', $result['port']);
    }

    // -----------------------------------------------------------------------
    // Values the way PHP reads them
    // -----------------------------------------------------------------------

    public function testEscapesComeOutTheWayPhpReadsThem(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_pass = 'it\'s \\ here';
$db_name = "say \"hi\" for \$5";
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame("it's \\ here", $result['pass']);
        self::assertSame('say "hi" for $5', $result['name']);
    }

    public function testEveryDoubleQuotedEscapeComesOutAsPhpReadsIt(): void
    {
        // Hex, octal and \u{...}: to PHP, "start\x41\101end" is startAAend.
        $path = $this->write('config.php', <<<'PHP'
<?php
return [
    'db_password' => "start\x41\101end",
    'db_user'     => "tab\there\u{e9}\u{0000041}",
    'db_name'     => "keep \q and \x and \u as they are",
    'db_host'     => "\x6c\157calhost",
];
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertSame("start\x41\101end", $result['pass']);
        self::assertSame('startAAend', $result['pass']);
        self::assertSame("tab\there\u{e9}A", $result['user']);
        self::assertSame('keep \q and \x and \u as they are', $result['name']);
        self::assertSame('localhost', $result['host']);
    }

    public function testAnEscapePhpCantReadLeavesTheValueOut(): void
    {
        // PHP refuses to load a file with \u{110000} (past the last character).
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_pass = "x\u{110000}y";
$db_user = "fan";
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertNull($result['pass']);
        self::assertSame('fan', $result['user']);
    }

    public function testAValueThePageWouldHaveToRunIsLeftOut(): void
    {
        // A variable put into a double-quoted string, or two strings joined, can't be
        // known without running the file: better an empty box than a wrong password.
        $path = $this->write('config.php', <<<'PHP'
<?php
$db_pass = "pre$suffix";
$db_user = 'first' . 'second';
$db_name = "two \\$sign";
PHP);

        $result = LegacyConfigReader::parse($path);
        self::assertNull($result['pass']);
        self::assertNull($result['user']);
        self::assertNull($result['name'], 'an escaped backslash before $ still puts the variable in');
    }

    // -----------------------------------------------------------------------
    // Error cases
    // -----------------------------------------------------------------------

    public function testThrowsOnMissingFile(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not found');
        LegacyConfigReader::parse($this->tmpDir . '/does_not_exist.php');
    }

    public function testThrowsOnOversizedFile(): void
    {
        // Write a file just over 1 MB
        $path = $this->write('big.php', str_repeat('x', 1_048_577));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too large');
        LegacyConfigReader::parse($path);
    }
}
