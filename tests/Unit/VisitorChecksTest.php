<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Support\FormGuard;
use Luster\Support\ScheduledChecks;
use Luster\Support\VisitorChecks;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Visitors starting the owner's own emails (S-A of the reminder emails plan,
 * docs/archive/PLAN_scheduled-emails-2026-11-13.md): whether something is due, the script
 * tag an embed adds, and public/cron/visit.php's answer.
 */
final class VisitorChecksTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private TracingPdo $pdo;
    private Application $app;
    private Database $db;
    private ?string $methodBefore;

    protected function setUp(): void
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
        $this->methodBefore = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::forgetTheTag();

        // A blank SMTP host fails straight away, with no network involved.
        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_visit_');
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
        $this->pdo->quiet('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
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

        $this->db = $this->app->getDatabase();
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
    }

    protected function tearDown(): void
    {
        if ($this->methodBefore === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->methodBefore;
        }
        self::forgetTheTag();
    }

    // -----------------------------------------------------------------------
    // Due or not
    // -----------------------------------------------------------------------

    public function testNoNextDueTimeYetIsDue(): void
    {
        // An install updated from before these checks: nothing has written one yet.
        self::assertTrue($this->checks()->due());
    }

    public function testATimeThatHasComeIsDueAndOneStillToComeIsNot(): void
    {
        $this->setting('scheduled_checks_next_due', self::NOW . ' 3');
        self::assertTrue($this->checks()->due(), 'due this very second');

        $this->setting('scheduled_checks_next_due', (self::NOW - 600) . ' 3');
        self::assertTrue($this->checks()->due());

        $this->setting('scheduled_checks_next_due', (self::NOW + 1) . ' 3');
        self::assertFalse($this->checks()->due());
    }

    public function testZeroMeansEveryEmailIsSwitchedOff(): void
    {
        $this->setting('scheduled_checks_next_due', '0 7');

        self::assertFalse($this->checks()->due());
    }

    public function testATimeThatCantBeReadIsDueSoTheRunWritesItAgain(): void
    {
        $this->setting('scheduled_checks_next_due', 'tomorrow');

        self::assertTrue($this->checks()->due());
    }

    public function testTheSwitchTurnsItOffAndNoRowOrNullMeansOn(): void
    {
        $this->setting('scheduled_checks_next_due', (self::NOW - 1) . ' 1');

        $this->setting(VisitorChecks::SWITCH, '0');
        self::assertFalse($this->checks()->due());

        $this->pdo->quiet("UPDATE lstr_site_settings SET setting_value = NULL WHERE setting_key = 'scheduled_visitor_trigger'");
        self::assertTrue($this->checks()->due(), 'NULL is on, like the other switches');

        $this->setting(VisitorChecks::SWITCH, '1');
        self::assertTrue($this->checks()->due());
    }

    public function testDueIsOneQuery(): void
    {
        $this->setting('scheduled_checks_next_due', (self::NOW + 60) . ' 1');

        $this->checks()->due();

        self::assertCount(1, $this->pdo->statements);
        self::assertMatchesRegularExpression('/^SELECT setting_key, setting_value FROM lstr_site_settings WHERE setting_key IN/', $this->pdo->statements[0]);
    }

    // -----------------------------------------------------------------------
    // The tag
    // -----------------------------------------------------------------------

    public function testAPageViewWithSomethingDueGetsTheScript(): void
    {
        $tag = $this->tag();

        $version = (string) filemtime(LUSTER_BASE . '/public/assets/js/luster-checks.js');
        self::assertSame(
            '<script src="https://example.com/luster/public/assets/js/luster-checks.js?v=' . $version . '"'
            . ' data-url="https://example.com/luster/public/cron/visit.php" async></script>',
            $tag,
        );
    }

    public function testNothingDueMeansNoScript(): void
    {
        $this->setting('scheduled_checks_next_due', (self::NOW + 60) . ' 1');

        self::assertSame('', $this->tag());
    }

    /** A page with several embeds: one tag, and one settings read. */
    public function testOnlyTheFirstEmbedOnAPageAsks(): void
    {
        self::assertNotSame('', $this->tag());
        self::assertSame('', $this->tag());
        self::assertSame('', $this->tag());
        self::assertCount(1, $this->pdo->statements);
    }

    /**
     * HTML drawn only to be thrown away (the bridge's counts-only draw) doesn't use
     * up the page's tag, and asks nothing: the next embed gets it.
     */
    public function testADrawInsideWithoutTagLeavesTheTagForTheNextEmbed(): void
    {
        $held = VisitorChecks::withoutTag(fn(): array => [$this->tag(), VisitorChecks::withoutTag(fn(): string => $this->tag()), $this->tag()]);

        self::assertSame(['', '', ''], $held);
        self::assertCount(0, $this->pdo->statements, 'Nothing was read while held back');
        self::assertNotSame('', $this->tag());
        self::assertSame('', $this->tag());
    }

    public function testWithoutTagStopsHoldingBackWhenTheDrawThrows(): void
    {
        try {
            VisitorChecks::withoutTag(static function (): never {
                throw new \RuntimeException('the draw failed');
            });
            self::fail('The exception should reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('the draw failed', $e->getMessage());
        }

        self::assertNotSame('', $this->tag());
    }

    public function testOnlyTheFirstEmbedAsksWhenNothingIsDueEither(): void
    {
        $this->setting('scheduled_checks_next_due', (self::NOW + 60) . ' 1');

        self::assertSame('', $this->tag());
        self::assertSame('', $this->tag());
        self::assertCount(1, $this->pdo->statements);
    }

    public function testAFormBeingSentGetsNoScriptAndNoRead(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        self::assertSame('', $this->tag());
        self::assertSame([], $this->pdo->statements);

        // ...and doesn't use up the page's one answer.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertNotSame('', $this->tag());
    }

    public function testNoRequestMethodIsNoPageView(): void
    {
        unset($_SERVER['REQUEST_METHOD']);

        self::assertSame('', $this->tag());
    }

    /** The admin's Embed Codes preview and Compat Test render embeds through FormGuard::preview(). */
    public function testThePreviewsGetNoScript(): void
    {
        self::assertSame('', FormGuard::preview(fn(): string => $this->tag()));
        self::assertSame([], $this->pdo->statements);
    }

    public function testAFailedReadMeansNoScriptAndNoError(): void
    {
        $this->pdo->failOn = '/FROM lstr_site_settings/';

        self::assertSame('', $this->tag());
    }

    public function testTheAddressIsEscaped(): void
    {
        $tag = VisitorChecks::tagFor($this->db, 'https://example.com/a"b&c/', fn(): int => self::NOW);

        self::assertStringContainsString('src="https://example.com/a&quot;b&amp;c/assets/js/luster-checks.js', $tag);
        self::assertStringContainsString('data-url="https://example.com/a&quot;b&amp;c/cron/visit.php"', $tag);
    }

    public function testTheApplicationsAddressIsUsed(): void
    {
        self::assertStringContainsString('data-url="https://example.com/luster/public/cron/visit.php"', VisitorChecks::tag($this->app));
    }

    // -----------------------------------------------------------------------
    // public/cron/visit.php
    // -----------------------------------------------------------------------

    /** The image goes first, then the response is let go, then the checks run. */
    public function testAVisitWithSomethingDueAnswersThenLetsGoThenRuns(): void
    {
        $calls = $this->visit('GET', $sent);

        self::assertSame(['send', 'finish', 'run'], $calls);
        self::assertSame(200, $sent['status']);
        self::assertSame('image/gif', $sent['headers']['Content-Type']);
        self::assertStringContainsString('no-store', $sent['headers']['Cache-Control']);
        self::assertSame((string) strlen($sent['body']), $sent['headers']['Content-Length']);
        $size = getimagesizefromstring($sent['body']);
        self::assertIsArray($size);
        self::assertSame([1, 1, 'image/gif'], [$size[0], $size[1], $size['mime']]);
    }

    public function testAVisitWithNothingDueOnlyReads(): void
    {
        $this->setting('scheduled_checks_next_due', (self::NOW + 60) . ' 1');

        $calls = $this->visit('GET', $sent);

        self::assertSame(['send'], $calls);
        self::assertSame('image/gif', $sent['headers']['Content-Type']);
        self::assertCount(1, $this->pdo->statements, 'the next-due read, nothing else');
    }

    public function testAVisitWithTheSwitchOffRunsNothing(): void
    {
        $this->setting(VisitorChecks::SWITCH, '0');

        self::assertSame(['send'], $this->visit('GET', $sent));
    }

    public function testAnythingButAGetIsTurnedAway(): void
    {
        $calls = $this->visit('POST', $sent);

        self::assertSame(['send'], $calls);
        self::assertSame(405, $sent['status']);
        self::assertSame('GET', $sent['headers']['Allow']);
        self::assertSame([], $this->pdo->statements);
    }

    public function testAFailedReadStillAnswersAndRunsNothing(): void
    {
        $this->pdo->failOn = '/FROM lstr_site_settings/';

        $calls = $this->visit('GET', $sent);

        self::assertSame(['send'], $calls);
        self::assertSame('image/gif', $sent['headers']['Content-Type']);
    }

    public function testNoSessionIsStarted(): void
    {
        $this->visit('GET', $sent);
        $this->tag();

        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
    }

    /**
     * The real wiring: handleVisit() prints the image and runs the checks through
     * Application::runScheduledNotifications() as a visitor. The overdue email
     * fails (no SMTP host), which still counts as the run's one try.
     */
    public function testHandleVisitRunsTheChecksAsAVisitor(): void
    {
        $this->only('overdue');
        $this->overdueListing();

        ob_start();
        VisitorChecks::handleVisit($this->app);
        $body = (string) ob_get_clean();

        self::assertStringStartsWith('GIF89a', $body);
        self::assertSame('visitor', $this->value('scheduled_checks_last_trigger'));
        self::assertNotNull($this->value('overdue_notify_last_sent'));
        self::assertMatchesRegularExpression('/^\d+ \d+$/', (string) $this->value('scheduled_checks_next_due'));

        // Straight after, nothing is due: the image, and only the read.
        $before = count($this->pdo->statements);
        ob_start();
        VisitorChecks::handleVisit($this->app);
        self::assertStringStartsWith('GIF89a', (string) ob_get_clean());
        self::assertCount(1, array_slice($this->pdo->statements, $before));
    }

    /** A visitor's run is held to the budget it's given. */
    public function testAVisitorRunGetsItsBudget(): void
    {
        $this->only('overdue');
        $this->overdueListing();

        $result = $this->app->runScheduledNotifications(ScheduledChecks::VISITOR, 0.0);

        self::assertSame(['ran' => [], 'left' => ['overdue']], $result);
        self::assertNull($this->value('overdue_notify_last_sent'), 'not started, so not claimed');
    }

    // -----------------------------------------------------------------------

    private function checks(): VisitorChecks
    {
        return new VisitorChecks($this->db, fn(): int => self::NOW);
    }

    private function tag(): string
    {
        return VisitorChecks::tagFor($this->db, 'https://example.com/luster/public', fn(): int => self::NOW);
    }

    /**
     * Runs answerVisit() with stand-ins, and returns the order they were called in.
     *
     * @param-out array{status: int, headers: array<string, string>, body: string}|null $sent
     * @return list<string>
     */
    private function visit(string $method, ?array &$sent): array
    {
        $calls = [];
        $sent  = null;
        $this->checks()->answerVisit(
            $method,
            send: function (int $status, array $headers, string $body) use (&$calls, &$sent): void {
                $calls[] = 'send';
                $sent    = ['status' => $status, 'headers' => $headers, 'body' => $body];
            },
            finish: function () use (&$calls): void {
                $calls[] = 'finish';
            },
            run: function () use (&$calls): void {
                $calls[] = 'run';
            },
        );

        return $calls;
    }

    /** Switches every check off but one: 'overdue', 'digest' or 'update'. */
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
        $stmt = $this->pdo->prepare('REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)');
        $stmt->execute([$key, $value]);
        array_pop($this->pdo->statements);
    }

    private function value(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        array_pop($this->pdo->statements);
        $value = $stmt->fetchColumn();

        return $value === false ? null : $value;
    }

    /** tag() answers once a request; each test is a new request. */
    private static function forgetTheTag(): void
    {
        (new ReflectionProperty(VisitorChecks::class, 'tagDecided'))->setValue(null, false);
    }
}
