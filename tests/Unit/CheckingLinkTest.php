<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\CheckingLink;
use Luster\Support\ScheduledChecks;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The checking link (S-B of the reminder emails plan, docs/archive/PLAN_scheduled-emails-2026-11-13.md):
 * public/cron/run.php?token=... runs the owner's own emails when a scheduling site opens
 * it. Only with the right token, only a GET, never with a session; a new token turns
 * the old link away. And the words Settings shows for when the checks last ran.
 */
final class CheckingLinkTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private TracingPdo $pdo;
    private Application $app;
    private SiteSettingsRepo $settings;

    /** @var array<string, mixed> */
    private array $getBefore;
    private ?string $methodBefore;

    protected function setUp(): void
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
        $this->getBefore    = $_GET;
        $this->methodBefore = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'GET';

        // A blank SMTP host fails straight away, with no network involved.
        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_link_');
        file_put_contents($cfgPath, '<?php return ' . var_export([
            'smtp_enabled'      => '1',
            'smtp_host'         => '',
            'owner_email'       => 'owner@example.com',
            'site_name'         => 'Test Site',
            'app_url'           => 'https://example.com/luster/public',
            'enth_table_prefix' => '',
            'timezone'          => 'UTC',
        ], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);

        $this->pdo            = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        $this->pdo->quiet('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->quiet(
            "CREATE TABLE lstr_error_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL DEFAULT 'error',
                message TEXT NOT NULL, source TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"
        );
        $this->pdo->quiet(
            'CREATE TABLE lstr_activity_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
        $this->pdo->quiet(
            "CREATE TABLE owned (
                listingid INTEGER PRIMARY KEY, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2
            )"
        );
        $this->pdo->quiet('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, last_updated TEXT NULL)');

        (new ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);
        $this->settings = new SiteSettingsRepo($this->app->getDatabase());
    }

    protected function tearDown(): void
    {
        $_GET = $this->getBefore;
        if ($this->methodBefore === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->methodBefore;
        }
    }

    // -----------------------------------------------------------------------
    // The token and the link
    // -----------------------------------------------------------------------

    public function testTheTokenIsMadeTheFirstTimeAndThenKept(): void
    {
        self::assertNull($this->value(CheckingLink::TOKEN));

        $first = CheckingLink::token($this->settings);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        self::assertSame($first, $this->value(CheckingLink::TOKEN), 'Saved');
        self::assertSame($first, CheckingLink::token($this->settings), 'and the same one next time');
    }

    public function testAReadThatFailsNeverMakesANewToken(): void
    {
        $saved                = CheckingLink::token($this->settings);
        $this->pdo->failOn    = '/SELECT setting_value FROM lstr_site_settings/';
        $this->pdo->failTimes = 1;

        try {
            CheckingLink::token($this->settings);
            self::fail('A failed read is no answer: it throws, so Settings leaves the link out for now');
        } catch (\PDOException) {
            // What SettingsController catches.
        }

        self::assertSame($saved, $this->value(CheckingLink::TOKEN), 'The link the scheduling site has still works');
        self::assertSame($saved, CheckingLink::token($this->settings), 'and the next page view shows it again');
    }

    public function testANewTokenReplacesTheOldOne(): void
    {
        $old = CheckingLink::token($this->settings);
        $new = CheckingLink::newToken($this->settings);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $new);
        self::assertNotSame($old, $new);
        self::assertSame($new, $this->value(CheckingLink::TOKEN));
    }

    public function testTheLinkIsAtTheInstallsPublicAddress(): void
    {
        self::assertSame('https://example.com/luster/public/cron/run.php?token=abc123', CheckingLink::url('https://example.com/luster/public/', 'abc123'));
        self::assertSame('https://example.com/luster/public/cron/run.php?token=abc123', CheckingLink::url('https://example.com/luster/public', 'abc123'));
    }

    // -----------------------------------------------------------------------
    // What the link answers
    // -----------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: ?string, 2: string, 3: int}> */
    public static function turnedAway(): array
    {
        $token = str_repeat('ab', 16);

        return [
            'no token saved yet'   => ['GET', null, '', 403],
            'an empty saved token' => ['GET', '', '', 403],
            'no token sent'        => ['GET', $token, '', 403],
            'the wrong token'      => ['GET', $token, str_repeat('cd', 16), 403],
            'nearly the token'     => ['GET', $token, substr($token, 0, -1), 403],
            'a POST'               => ['POST', $token, $token, 405],
            'a HEAD'               => ['HEAD', $token, $token, 405],
        ];
    }

    /** @dataProvider turnedAway */
    public function testWithoutTheRightTokenOrAsAnythingButAGetNothingRuns(string $method, ?string $expected, string $sent, int $status): void
    {
        $ran    = false;
        $answer = CheckingLink::answer($method, $expected, $sent, static function () use (&$ran): array {
            $ran = true;
            return ['ran' => [], 'left' => []];
        });

        self::assertSame($status, $answer['status']);
        self::assertArrayHasKey('error', $answer['body']);
        self::assertFalse($ran, 'Nothing ran');
    }

    public function testTheRightTokenRunsTheChecksAndSaysWhatHappened(): void
    {
        $token  = str_repeat('ab', 16);
        $calls  = 0;
        $answer = CheckingLink::answer('GET', $token, $token, static function () use (&$calls): array {
            $calls++;
            return ['ran' => ['overdue' => 'sent'], 'left' => ['digest']];
        });

        self::assertSame(1, $calls);
        self::assertSame(200, $answer['status']);
        self::assertSame(
            '{"ok":true,"ran":{"overdue":"sent"},"left":["digest"],"not_due":["update_fetch","update_email","wishlist_watch","own_listings_email"]}',
            json_encode($answer['body']),
        );
    }

    public function testNothingDueStillAnswersWithAnObject(): void
    {
        $token  = str_repeat('ab', 16);
        $answer = CheckingLink::answer('GET', $token, $token, static fn(): array => ['ran' => [], 'left' => []]);

        self::assertSame('{"ok":true,"ran":{},"left":[],"not_due":' . json_encode(ScheduledChecks::JOBS) . '}', json_encode($answer['body']));
    }

    // -----------------------------------------------------------------------
    // public/cron/run.php, wired to the install
    // -----------------------------------------------------------------------

    public function testTheLinkRunsADueCheckAsTheLink(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $_GET['token'] = CheckingLink::token($this->settings);

        $body = $this->open();

        self::assertTrue($body['ok'] ?? false, json_encode($body));
        self::assertArrayHasKey('overdue', $body['ran']);
        self::assertSame('link', $this->value('scheduled_checks_last_trigger'));
        self::assertNotNull($this->value('overdue_notify_last_sent'));
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'No session');

        // Opened again straight away: nothing is due.
        $again = $this->open();
        self::assertSame([], $again['ran']);
        self::assertContains('overdue', $again['not_due']);
    }

    public function testTheOldLinkIsTurnedAwayOnceThereIsANewOne(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $_GET['token'] = CheckingLink::token($this->settings);
        CheckingLink::newToken($this->settings);

        self::assertSame(['error' => 'Forbidden'], $this->open());
        self::assertNull($this->value('overdue_notify_last_sent'), 'Nothing ran');
        self::assertNull($this->value('scheduled_checks_last_trigger'));
    }

    public function testATokenSentAsAListIsNoToken(): void
    {
        CheckingLink::token($this->settings);
        $_GET['token'] = ['anything'];

        self::assertSame(['error' => 'Forbidden'], $this->open());
    }

    // -----------------------------------------------------------------------
    // Settings > Notifications: when the checks last ran
    // -----------------------------------------------------------------------

    /** @return array<string, array{0: ?string, 1: ?string, 2: string}> */
    public static function lastChecks(): array
    {
        $at = static fn(int $ago): string => (string) (self::NOW - $ago);

        return [
            'never'                   => [null, null, 'Not yet'],
            'a blank time'            => ['', 'visitor', 'Not yet'],
            'a time it can\'t read'   => ['soon', 'visitor', 'Not yet'],
            'zero'                    => ['0', 'visitor', 'Not yet'],
            'seconds ago'             => [$at(20), 'visitor', 'Just now, by a visitor'],
            'one minute'              => [$at(60), 'visitor', '1 minute ago, by a visitor'],
            'minutes'                 => [$at(25 * 60), 'admin', '25 minutes ago, while you were signed in'],
            'one hour'                => [$at(3600), 'link', '1 hour ago, by your checking link'],
            'hours'                   => [$at(3 * 3600 + 59), 'visitor', '3 hours ago, by a visitor'],
            'days'                    => [$at(2 * 86400), 'task', '2 days ago, by your scheduled task'],
            'a trigger it doesn\'t know' => [$at(3600), 'mystery', '1 hour ago'],
            'a time in the future'    => [$at(-300), 'visitor', 'Just now, by a visitor'],
        ];
    }

    /** @dataProvider lastChecks */
    public function testSettingsSaysWhenTheChecksLastRanAndWhatStartedThem(?string $lastRun, ?string $trigger, string $words): void
    {
        self::assertSame($words, CheckingLink::lastChecked($lastRun, $trigger, self::NOW));
    }

    // -----------------------------------------------------------------------

    /** @return array<string, mixed> What public/cron/run.php printed, as JSON. */
    private function open(): array
    {
        ob_start();
        CheckingLink::handle($this->app);
        $printed = (string) ob_get_clean();
        $body    = json_decode($printed, true);
        self::assertIsArray($body, 'JSON: ' . $printed);

        return $body;
    }

    private function only(string $check): void
    {
        $this->setting('overdue_notify_enabled', $check === 'overdue' ? '1' : '0');
        $this->setting('pending_digest_enabled', $check === 'digest' ? '1' : '0');
        $this->setting('update_email_notify', $check === 'update' ? '1' : '0');
    }

    private function overdueListing(): void
    {
        $this->pdo->quiet("INSERT INTO owned (listingid, title, url, status) VALUES (1, 'Moon', 'https://example.com/moon/', 2)");
        $this->pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated) VALUES (1, '2000-01-01')");
    }

    private function setting(string $key, string $value): void
    {
        $this->pdo->prepare('REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
    }

    private function value(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }
}
