<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Application;
use Luster\Core\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Runs the real automatic overdue check. Settings used to say "Last notification
 * sent" with the time of the last check, even when nothing was overdue and no
 * email went out, so it looked like the email was sent and lost. Settings now
 * reads overdue_notify_last_emailed, which only a delivered email sets.
 */
final class OverdueNotificationTest extends TestCase
{
    private Application $app;
    private PDO $pdo;
    private string $zoneBefore;

    protected function setUp(): void
    {
        $this->zoneBefore = date_default_timezone_get();

        // The overdue check reads its email template from here. Without it the check
        // fails before reaching the mailer, which looked like a mail failure.
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

        // A blank SMTP host fails straight away, with no network involved.
        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_overdue_');
        file_put_contents($cfgPath, '<?php return ' . var_export([
            'smtp_enabled'      => '1',
            'smtp_host'         => '',
            'owner_email'       => 'owner@example.com',
            'site_name'         => 'Test Site',
            'enth_table_prefix' => '',
            'timezone'          => 'Asia/Tokyo',
        ], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);

        // SiteSettingsRepo's save is written for MySQL, so swap in SQLite's spelling of it.
        $this->pdo = new class ('sqlite::memory:') extends PDO {
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                return parent::prepare(str_replace(
                    'ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                    'ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value',
                    $query,
                ), $options);
            }
        };
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $this->pdo->exec(
            "CREATE TABLE lstr_error_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                level TEXT NOT NULL DEFAULT 'error',
                message TEXT NOT NULL,
                source TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"
        );
        $this->pdo->exec(
            "CREATE TABLE owned (
                listingid INTEGER PRIMARY KEY,
                title TEXT NOT NULL DEFAULT '',
                subject TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '',
                status INTEGER NOT NULL DEFAULT 2
            )"
        );
        $this->pdo->exec('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, last_updated TEXT NULL)');

        (new ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        // Only the overdue email is under test.
        $this->setSetting('pending_digest_enabled', '0');
        $this->setSetting('update_email_notify', '0');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zoneBefore);
    }

    public function testNothingOverdueSendsNoEmailAndSettingsStillSaysNever(): void
    {
        $this->addListing(1, date('Y-m-d'));

        $this->app->runScheduledNotifications();

        self::assertSame([], $this->failures());
        self::assertNull($this->setting('overdue_notify_last_emailed'));
        self::assertNotNull($this->setting('overdue_notify_last_sent'), 'the check still waits a day');
    }

    public function testFailedEmailIsNotShownAsSentAndIsOnlyTriedOnceADay(): void
    {
        $this->addListing(1, '2000-01-01');

        $this->app->runScheduledNotifications();
        $this->app->runScheduledNotifications();
        $this->app->runScheduledNotifications();

        $failures = $this->failures();
        self::assertCount(1, $failures);
        self::assertStringStartsWith('Overdue notification failed: Email send failed:', $failures[0]);
        self::assertNull($this->setting('overdue_notify_last_emailed'));
        self::assertNotNull($this->setting('overdue_notify_last_sent'));
    }

    public function testChecksUseTheTimeZoneFromSettings(): void
    {
        date_default_timezone_set('Pacific/Pago_Pago');
        $this->setSetting('overdue_notify_enabled', '0');

        $this->app->runScheduledNotifications();

        self::assertSame('Asia/Tokyo', date_default_timezone_get());
    }

    private function addListing(int $id, ?string $lastUpdated): void
    {
        $this->pdo->prepare('INSERT INTO owned (listingid, title, url, status) VALUES (?, ?, ?, 2)')
            ->execute([$id, 'Listing ' . $id, 'https://example.com/' . $id . '/']);
        $this->pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated) VALUES (?, ?)')
            ->execute([$id, $lastUpdated]);
    }

    /** @return list<string> Error Log messages from the overdue check, oldest first. */
    private function failures(): array
    {
        return $this->pdo
            ->query("SELECT message FROM lstr_error_log WHERE source = 'Application::runOverdueCheck' ORDER BY id")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    private function setting(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : $value;
    }

    private function setSetting(string $key, string $value): void
    {
        $this->pdo->prepare('REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')
            ->execute([$key, $value]);
    }
}
