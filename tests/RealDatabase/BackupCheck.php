<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\BackupService;
use PDO;
use ZipArchive;

/**
 * Backups on a real server (Fanatically Phase 7, unit 7-5a; plan design D), on a site of
 * their own:
 *  - one snapshot: on a connection that starts at READ COMMITTED, a row saved to two
 *    tables while the backup is between them is in neither, so they never disagree;
 *  - a restore: a backup made while an uploaded SQL file's staging tables are there,
 *    restored into an empty database, has every table's rows and no staging tables;
 *  - a member table the registry writes with capitals is backed up, on a server that
 *    ignores them in table names and on one that doesn't;
 *  - a MyISAM table in the backup is named as one it can't read at one moment (7-5b);
 *  - a table bigger than PHP's memory limit: backed up by a child process with a 32 MB
 *    limit, through the backup's own connection (unbuffered), and checked.
 */
final class BackupCheck
{
    private const STAGING = 'lstr_tmp_0123456789abcdef_members';

    /** Where every Luster backup has kept its SQL (BackupService::SQL_ENTRY), so this check reads older versions' too. */
    private const SQL_ENTRY = 'database/luster_database.sql';

    public static function run(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $report->section('Backups');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();

        self::snapshot($report, $server, $site);
        self::midRowFailure($report, $server, $site);
        self::restored($report, $server, $site);
        self::memberTableCase($report, $site);
        self::notAtOneMoment($report, $site);
        self::biggerThanMemory($report, $site);
    }

    /**
     * Unit 7-5b: the tables a backup can't read at one moment (not InnoDB) are the ones
     * the Preview's backup card names, and a MyISAM table outside the backup isn't one.
     */
    private static function notAtOneMoment(Report $report, LusterSite $site): void
    {
        $pdo = $site->pdo();
        $pdo->exec('CREATE TABLE `lstr_old_myisam` (`id` INT NOT NULL PRIMARY KEY) ENGINE=MyISAM');
        $pdo->exec('CREATE TABLE `not_luster_myisam` (`id` INT NOT NULL PRIMARY KEY) ENGINE=MyISAM');
        try {
            $outside = (new BackupService($site->luster(), $site->root, ''))->tablesOutsideTheSnapshot();
        } finally {
            $pdo->exec('DROP TABLE `lstr_old_myisam`');
            $pdo->exec('DROP TABLE `not_luster_myisam`');
        }
        $report->check(
            'Backups: a MyISAM table in the backup is named as one it can\'t read at one moment, and only that one',
            $outside === ['lstr_old_myisam'],
            json_encode($outside)
        );
    }

    /**
     * A listing whose member table the registry writes with capitals: where the server
     * ignores them (lower_case_table_names isn't 0) the table is listed in small letters
     * and the listing still works, so it's backed up; where it doesn't, the table has
     * those capitals and is backed up as it is.
     */
    private static function memberTableCase(Report $report, LusterSite $site): void
    {
        $pdo        = $site->pdo();
        $ignoreCase = (int) $pdo->query('SELECT @@lower_case_table_names')->fetchColumn() !== 0;
        $pdo->exec('CREATE TABLE `Case_Members` (`email` VARCHAR(255) NOT NULL PRIMARY KEY, `name` VARCHAR(255) NULL) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO `Case_Members` VALUES ('case@fans.test', 'Case')");
        $pdo->exec("INSERT INTO `owned` (`title`, `dbtable`, `additional`) VALUES ('Case', 'Case_Members', '')");
        $listedAs = $ignoreCase ? 'case_members' : 'Case_Members';

        try {
            $backup = (new BackupService($site->luster(), $site->root, ''))->createZip('database');
            $sql    = self::sqlOf($backup['path']);
            unlink($backup['path']);
        } catch (\Throwable $e) {
            $report->fail('Backups: the backup with a member table written with capitals was made', get_class($e) . ': ' . $e->getMessage());
            return;
        } finally {
            $pdo->exec("DELETE FROM `owned` WHERE `dbtable` = 'Case_Members'");
            $pdo->exec('DROP TABLE `Case_Members`');
        }
        $report->check(
            'Backups: a member table the registry writes with capitals is backed up (lower_case_table_names = ' . ($ignoreCase ? 'not 0' : '0') . ')',
            str_contains($sql, "INSERT INTO `{$listedAs}` (`email`, `name`) VALUES ('case@fans.test', 'Case');"),
            'listed as ' . $listedAs
        );
    }

    private static function snapshot(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $pdo = $site->pdo();
        foreach (['lstr_snap_a', 'lstr_snap_b'] as $table) {
            $pdo->exec("CREATE TABLE `{$table}` (`id` INT NOT NULL PRIMARY KEY, `note` VARCHAR(20) NOT NULL) ENGINE=InnoDB");
            $pdo->exec("INSERT INTO `{$table}` VALUES (1, 'before')");
        }

        // The backup's connection starts at READ COMMITTED, where each read would see
        // the latest rows; another connection saves a row to both tables once the
        // backup has read the first and is about to read the second.
        /** @var HookedPdo $export */
        $export = $server->connect($site->database, HookedPdo::class);
        $export->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $export->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $writer = $server->connect($site->database);
        $wrote  = false;
        $export->beforeQuery = static function (string $sql) use ($writer, &$wrote): void {
            if (!$wrote && str_starts_with($sql, 'SELECT * FROM `lstr_snap_b`')) {
                $wrote = true;
                $writer->beginTransaction();
                $writer->exec("INSERT INTO `lstr_snap_a` VALUES (2, 'during')");
                $writer->exec("INSERT INTO `lstr_snap_b` VALUES (2, 'during')");
                $writer->commit();
            }
        };

        try {
            $backup = (new BackupService($site->luster(), $site->root, '', static fn(): PDO => $export))->createZip('database');
            $sql    = self::sqlOf($backup['path']);
            unlink($backup['path']);
        } catch (\Throwable $e) {
            $report->fail('Backups: the snapshot backup was made', get_class($e) . ': ' . $e->getMessage());
            return;
        } finally {
            $export->beforeQuery = null;
        }
        $a = substr_count($sql, 'INSERT INTO `lstr_snap_a`');
        $b = substr_count($sql, 'INSERT INTO `lstr_snap_b`');
        $report->check(
            'Backups: from READ COMMITTED, a row saved to two tables while the backup runs is in neither (one snapshot)',
            $wrote && $a === 1 && $b === 1 && (int) $site->value('SELECT COUNT(*) FROM lstr_snap_b') === 2,
            "rows written: a {$a}, b {$b}"
        );
    }

    /**
     * A write that fails in the middle of a table's rows, on an unbuffered connection:
     * the rows' result is closed before the snapshot is rolled back, which MySQL would
     * refuse with the result still open, so the connection is left as it was.
     */
    private static function midRowFailure(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $export = $server->connect($site->database);
        $export->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $write  = static fn($handle, string $data) => str_starts_with($data, 'INSERT INTO') ? 0 : fwrite($handle, $data);
        $failed = '';
        try {
            (new BackupService($site->luster(), $site->root, '', static fn(): PDO => $export, $write))->createZip('database');
        } catch (\Throwable $e) {
            $failed = $e->getMessage();
        }
        try {
            $answers = (int) $export->query('SELECT 1')->fetchColumn() === 1;
        } catch (\Throwable) {
            $answers = false;
        }
        $left = glob($site->root . '/storage/cache/luster_backup_*') ?: [];
        $report->check(
            'Backups: a write that fails in the middle of a table ends the snapshot on an unbuffered connection, and leaves nothing',
            str_contains($failed, "couldn't write the database to the backup") && !$export->inTransaction() && $answers && $left === [],
            "error: {$failed}\nleft: " . implode(', ', array_map('basename', $left))
        );
    }

    private static function restored(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        // An uploaded SQL file's staging table, with an old site's password hash in it.
        $pdo = $site->pdo();
        $pdo->exec('CREATE TABLE `' . self::STAGING . '` (`email` VARCHAR(255), `password` VARCHAR(255)) ENGINE=InnoDB');
        $pdo->exec('INSERT INTO `' . self::STAGING . "` VALUES ('old@example.com', '\$2y\$10\$oldsitehash')");
        // A setting to compare row for row, with a line break and a quote in it.
        $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute(['owned_template', "<p>It's {title};\nrestored</p>"]);

        try {
            $backup = (new BackupService($site->luster(), $site->root, ''))->createZip('database');
            $sql    = self::sqlOf($backup['path']);
            unlink($backup['path']);
        } catch (\Throwable $e) {
            $report->fail('Backups: the backup to restore was made', get_class($e) . ': ' . $e->getMessage());
            return;
        }
        $report->check('Backups: the staging table and its hash are left out', !str_contains($sql, self::STAGING) && !str_contains($sql, 'oldsitehash'));

        $restored = $server->connect($server->createDatabase('restored'));
        try {
            foreach (explode(";\n", $sql) as $statement) {
                $lines     = array_filter(explode("\n", $statement), static fn(string $line): bool => !str_starts_with($line, '--'));
                $statement = trim(implode("\n", $lines));
                if ($statement !== '') {
                    $restored->exec($statement);
                }
            }
        } catch (\Throwable $e) {
            $report->fail('Backups: the backup restores into an empty database', get_class($e) . ': ' . $e->getMessage());
            return;
        }

        $tablesOf = static fn(PDO $db): array => array_map('strval', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
        $expected = array_values(array_filter($tablesOf($pdo), static fn(string $t): bool => $t !== self::STAGING));
        $got      = $tablesOf($restored);
        sort($expected);
        sort($got);
        $differ = [];
        foreach ($expected as $table) {
            $want = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            $have = in_array($table, $got, true) ? (int) $restored->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() : -1;
            if ($want !== $have) {
                $differ[] = "{$table}: {$want} here, {$have} restored";
            }
        }
        // Row for row, but for the backups' own notes (BackupRecord, unit 7-5b): each
        // backup notes itself once it has checked out, after its dump was read.
        $settings     = "SELECT setting_key, setting_value FROM lstr_site_settings WHERE setting_key NOT LIKE 'backup\\_checked\\_%' ORDER BY 1";
        $here         = $pdo->query($settings)->fetchAll(PDO::FETCH_KEY_PAIR);
        $there        = $restored->query($settings)->fetchAll(PDO::FETCH_KEY_PAIR);
        $sameSettings = $here === $there && $here !== [];
        if (!$sameSettings) {
            $differ[] = 'lstr_site_settings differs at: ' . implode(', ', array_keys(array_diff_assoc($here, $there) + array_diff_assoc($there, $here)));
        }
        $report->check(
            'Backups: restored into an empty database, every table has its rows, and there are no staging tables',
            $got === $expected && $differ === [] && $sameSettings,
            implode("\n", $differ) . "\nmissing: " . implode(', ', array_diff($expected, $got)) . "\nextra: " . implode(', ', array_diff($got, $expected))
        );
    }

    private static function biggerThanMemory(Report $report, LusterSite $site): void
    {
        // About 41 MB of rows in one table, and a child process allowed 32 MB.
        $pdo = $site->pdo();
        $pdo->exec('CREATE TABLE `lstr_big_rows` (`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `body` MEDIUMTEXT NOT NULL) ENGINE=InnoDB');
        $body = str_repeat('A row of a Luster backup bigger than its memory. ', 46);
        $add  = $pdo->prepare('INSERT INTO `lstr_big_rows` (`body`) VALUES ' . implode(', ', array_fill(0, 20, '(?)')));
        for ($i = 0; $i < 900; $i++) {
            $add->execute(array_fill(0, 20, $body . $i));
        }

        $script = dirname($site->root) . '/backup-child.php';
        file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1] . '/vendor/autoload.php';
$config  = new Luster\Core\Config($argv[1] . '/config/app.php');
$service = new Luster\Core\BackupService(new Luster\Core\Database($config), $argv[1], '');
$backup  = $service->createZip('database');
$zip     = new ZipArchive();
$zip->open($backup['path']);
$size    = $zip->statName('database/luster_database.sql')['size'];
$zip->close();
unlink($backup['path']);
echo json_encode(['sql' => $size, 'peak' => memory_get_peak_usage(true)]);
PHP);
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'display_errors=stderr', $script, $site->root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            $report->fail('Backups: the low-memory backup ran', 'could not start PHP');
            return;
        }
        $out  = (string) stream_get_contents($pipes[1]);
        $err  = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);
        unlink($script);
        $pdo->exec('DROP TABLE `lstr_big_rows`');

        $result = json_decode($out, true);
        $report->check(
            'Backups: a table bigger than PHP\'s memory limit is backed up in full by a child allowed 32 MB',
            // The SQL is bigger than everything the child may use, and it stayed within that.
            $code === 0 && is_array($result) && $result['sql'] > 32 * 1024 * 1024 && $result['peak'] <= 32 * 1024 * 1024,
            "exit {$code}, " . $out . "\n" . $err
        );
    }

    private static function sqlOf(string $zipPath): string
    {
        $zip = new ZipArchive();
        $zip->open($zipPath);
        $sql = (string) $zip->getFromName(self::SQL_ENTRY);
        $zip->close();
        return $sql;
    }
}
