<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Wishlist\Watcher\MatchingLock;
use Luster\Addons\Wishlist\Watcher\WatchDelivery;
use Luster\Addons\Wishlist\Watcher\WishlistWatchMatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchRepo;
use Luster\Addons\Wishlist\Watcher\WishlistWatcher;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\GuardedFetch;
use Luster\Core\NetworkAddressGuard;
use Luster\Core\PendingItemsDigest;
use Luster\Core\UpdateChecker;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Support\ScheduledChecks;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Wishlist Watcher, unit W4b: the email. End to end through the scheduled-checks
 * runner with the real watcher (TFL's feed faked behind GuardedFetch's transport),
 * and the send itself (WatchDelivery::send()) for the check right before sending.
 */
final class WatchEmailTest extends TestCase
{
    private const DAY  = 86400;
    private const HOUR = 3600;

    private int $now = 1_800_000_000;

    private TracingPdo $pdo;
    private Database $db;
    private Config $config;
    private NetworkUpdatesRepo $updates;

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];
    private int $tries = 0;
    private bool $mailDown = false;

    /** @var list<array{id: int, subject: string}> TFL's feed, newest first */
    private array $feed = [];

    /** @var array{email_open: bool, email_risk: bool, days: int} */
    private array $settings = ['email_open' => true, 'email_risk' => true, 'days' => 30];

    protected function setUp(): void
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
        $this->config = self::config('owner@example.com');

        $this->pdo            = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        foreach (array_filter(array_map('trim', explode(';', NetworkUpdatesTables::DDL . ';' . NetworkUpdatesTables::WISHLIST_DDL))) as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->pdo->quiet("CREATE TABLE lstr_error_log (id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL DEFAULT 'error',
            message TEXT NOT NULL, source TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->quiet('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
            description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->pdo->quiet("CREATE TABLE owned (listingid INTEGER PRIMARY KEY, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2)");
        $this->pdo->quiet('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, last_updated TEXT NULL)');

        $this->db = new Database($this->config);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
        $this->updates = new NetworkUpdatesRepo($this->db);

        foreach (['overdue_notify_enabled' => '0', 'pending_digest_enabled' => '0', 'update_email_notify' => '0', WishlistWatcher::ENABLED => '1'] as $key => $value) {
            $this->updates->saveSetting($key, $value);
        }
        NetworkAddressGuard::useResolverForTests(static fn(string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        NetworkAddressGuard::useResolverForTests(null);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // Through the runner
    // -----------------------------------------------------------------------

    public function testAnAutomaticCheckEmailsWhatItFoundOnce(): void
    {
        $this->wish('Moonlit Harbor');
        $this->open(5000, 'Moonlit Harbor');

        $run = $this->runner()->run('task');

        self::assertSame(['wishlist_watch' => 'done, emailed'], $run['ran']);
        self::assertCount(1, $this->sent);
        self::assertSame('owner@example.com', $this->sent[0]['to']);
        self::assertSame('[Test Site] Wishlist Watcher: 1 opening', $this->sent[0]['subject']);
        self::assertStringContainsString("Open now:\n- Moonlit Harbor (TFL): Movies: F/U/C/O, ", $this->sent[0]['body']);
        self::assertStringContainsString("\n  https://thefanlistings.org/updates/2026/11/5000/", $this->sent[0]['body']);
        self::assertStringContainsString('news about your wishes on Test Site:', $this->sent[0]['body'], 'the template, filled in');
        self::assertStringContainsString("https://example.com/luster/admin/wishlist/watcher\n", $this->sent[0]['body']);
        self::assertStringNotContainsString("\r", $this->sent[0]['body'], 'one kind of line break, whatever the template file has');
        self::assertSame([['sent', '']], $this->states());
        self::assertSame(['wishlist.watcher_email'], $this->activity());

        $this->now += 13 * self::HOUR;
        self::assertSame(['wishlist_watch' => 'done'], $this->runner()->run('task')['ran'], 'nothing new: no email');
        self::assertCount(1, $this->sent);
    }

    public function testAFailedEmailKeepsWaitingAndGoesWithTheNextCheck(): void
    {
        $this->wish('Moonlit Harbor');
        $this->open(5000, 'Moonlit Harbor');
        $this->mailDown = true;

        $run = $this->runner()->run('task');

        self::assertSame(['wishlist_watch' => 'done, email failed'], $run['ran']);
        self::assertSame([['waiting', '']], $this->states());
        self::assertSame(['Wishlist Watcher email failed: RuntimeException'], $this->errors(), 'no message: it can hold addresses');
        $status = $this->delivery()->status();
        self::assertSame(['waiting' => 1, 'failed_at' => $this->now], $status);

        $this->mailDown = false;
        $this->now += 13 * self::HOUR;
        self::assertSame(['wishlist_watch' => 'done, emailed'], $this->runner()->run('task')['ran']);
        self::assertSame([['sent', '']], $this->states());
        self::assertSame(['waiting' => 0, 'failed_at' => null], $this->delivery()->status(), 'the failure is behind it');
    }

    public function testWithoutAContactEmailNothingGoesAndTheFindsKeepWaiting(): void
    {
        $this->config = self::config('');
        $this->wish('Moonlit Harbor');
        $this->open(5000, 'Moonlit Harbor');

        $run = $this->runner()->run('task');

        self::assertSame(['wishlist_watch' => 'done, no contact email'], $run['ran']);
        self::assertSame(0, $this->tries);
        self::assertSame([['waiting', '']], $this->states());
    }

    /** @return array<string, array{0: string, 1: list<array{0: string, 1: string}>}> */
    public static function switchedOffMidRun(): array
    {
        return [
            'openings off' => [WishlistWatcher::EMAIL_OPEN, [['cancelled', 'switched_off']]],
            'the watcher off' => [WishlistWatcher::ENABLED, [['waiting', '']]],
        ];
    }

    /**
     * Switched off while the check was reading the feeds: the switch as it is right
     * before sending counts, not as the run found it.
     *
     * @param list<array{0: string, 1: string}> $after
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('switchedOffMidRun')]
    public function testASwitchTurnedOffDuringTheCheckStopsItsEmail(string $switch, array $after): void
    {
        $this->wish('Moonlit Harbor');
        $this->open(5000, 'Moonlit Harbor');
        // After matching, as the run tidies old posts.
        $this->pdo->beforeStatement = function (string $sql) use ($switch): void {
            if (str_starts_with(trim($sql), 'DELETE FROM lstr_network_update_mentions')) {
                $this->pdo->beforeStatement = null;
                $this->updates->saveSetting($switch, '0');
            }
        };

        $run = $this->runner()->run('task');

        self::assertSame(['wishlist_watch' => 'done'], $run['ran']);
        self::assertSame(0, $this->tries);
        self::assertSame($after, $this->states(), 'switched back on later, it goes (the watcher) or stays off (openings)');
    }

    public function testARunThatLostItsLockAfterMatchingSendsNothing(): void
    {
        $this->wish('Moonlit Harbor');
        $this->open(5000, 'Moonlit Harbor');
        // Its connection drops while it tidies old posts, after matching.
        $this->pdo->beforeStatement = function (string $sql): void {
            if (str_starts_with(trim($sql), 'DELETE FROM lstr_network_update_mentions')) {
                $this->pdo->locksHeld = [];
            }
        };

        $run = $this->runner()->run('task');

        self::assertSame(['wishlist_watch' => 'done'], $run['ran']);
        self::assertSame(0, $this->tries);
        self::assertSame([['waiting', '']], $this->states(), 'the next check sends it');
    }

    /** Not even an email that's waiting from an automatic check: the owner is on the page. */
    public function testCheckNowNeverEmails(): void
    {
        $this->wish('Moonlit Harbor');
        $this->open(5000, 'Moonlit Harbor');
        $this->mailDown = true;
        $this->runner()->run('task');
        self::assertSame([['waiting', '']], $this->states(), 'waiting after a failed try');
        $this->mailDown = false;
        $this->wish('Velvet Comet');
        $this->open(5001, 'Velvet Comet');

        $run = $this->watcher()->runClaimed('check_now', true, 24, new Deadline(20.0, fn(): float => 0.0), $this->sendClosure());

        self::assertSame('', $run->email);
        self::assertSame(1, $this->tries, "only the automatic check's failed try");
        self::assertSame([['waiting', ''], ['not_needed', '']], $this->states());
    }

    /** A visitor's request talks to the mail server once: after the watcher's email, the overdue one waits. */
    public function testAfterTheWatchersEmailAVisitorsRequestLeavesTheOtherEmail(): void
    {
        $this->wish('Moonlit Harbor');
        $this->open(5000, 'Moonlit Harbor');
        $this->overdueListing(); // due a day after 1970; the watcher, never run, half a day after: it goes first

        $run = $this->runner()->run('visitor');

        self::assertSame(['wishlist_watch' => 'done, emailed'], $run['ran']);
        self::assertSame(['overdue'], $run['left']);
        self::assertSame(['[Test Site] Wishlist Watcher: 1 opening'], array_column($this->sent, 'subject'));
    }

    public function testAFailedWatcherEmailStillCountsAsTheVisitorsOne(): void
    {
        $this->wish('Moonlit Harbor');
        $this->open(5000, 'Moonlit Harbor');
        $this->overdueListing();
        $this->mailDown = true;

        $run = $this->runner()->run('visitor');

        self::assertSame(['wishlist_watch' => 'done, email failed'], $run['ran']);
        self::assertSame(['overdue'], $run['left']);
        self::assertSame(1, $this->tries);
    }

    public function testAWatcherWithNothingToSendLeavesTheVisitorsEmailFree(): void
    {
        $this->wish('Velvet Comet');
        $this->open(5000, 'Moonlit Harbor');
        $this->overdueListing();

        $run = $this->runner()->run('visitor');

        self::assertSame(['wishlist_watch' => 'done', 'overdue' => 'sent'], $run['ran']);
        self::assertSame(['[Test Site] Overdue fanlistings'], array_column($this->sent, 'subject'));
    }

    // -----------------------------------------------------------------------
    // The check right before sending
    // -----------------------------------------------------------------------

    public function testOnlyWhatStillPassesTheRuleGoesInTheEmail(): void
    {
        $seen     = $this->wish('Moonlit Harbor');
        $granted  = $this->wish('Velvet Comet');
        $moved    = $this->wish('Glass Orchard');
        $kept     = $this->wish('Paper Lantern');
        $this->post(1, -3, [self::opening('Moonlit Harbor'), self::opening('Velvet Comet'), self::opening('Glass Orchard'), self::opening('Paper Lantern')]);
        $this->pass();
        self::assertSame(4, $this->inState('waiting'));

        // What happens between that check and the next one's email, with no matching pass in between.
        $this->pdo->quiet('UPDATE ' . WishlistWatchRepo::MATCHES . " SET seen_at = {$this->now} WHERE wishlist_id = {$seen}");
        $this->pdo->quiet("UPDATE lstr_wishlist SET type = 'granted' WHERE id = {$granted}");
        $this->post(2, -1, [new UpdateMention(UpdateMention::TAKEN, 'Glass Orchard', '', '', 'Moved', null)]);

        $outcome = $this->delivery()->send($this->sendClosure(), $this->settings, 'owner@example.com', 'Test Site', 'https://example.com/admin/wishlist/watcher', $this->now);

        self::assertSame(WatchDelivery::EMAILED, $outcome);
        self::assertStringContainsString('- Paper Lantern (TFL)', $this->sent[0]['body']);
        foreach (['Moonlit Harbor', 'Velvet Comet', 'Glass Orchard'] as $left) {
            self::assertStringNotContainsString($left, $this->sent[0]['body']);
        }
        self::assertSame([['cancelled', 'seen']], $this->states($seen));
        self::assertSame([['cancelled', 'wish_changed']], $this->states($granted));
        self::assertSame([['cancelled', 'superseded']], $this->states($moved), 'no pass yet for the move itself');
        self::assertSame([['sent', '']], $this->states($kept));
    }

    public function testNothingLeftAfterTheCheckMeansNothingSentAndNothingTried(): void
    {
        $this->wish('Moonlit Harbor');
        $this->post(1, -3, [self::opening('Moonlit Harbor')]);
        $this->pass();
        $this->settings['email_open'] = false;

        $outcome = $this->delivery()->send($this->sendClosure(), $this->settings, 'owner@example.com', 'Test Site', '', $this->now);

        self::assertSame('', $outcome);
        self::assertSame(0, $this->tries);
        self::assertSame([['cancelled', 'switched_off']], $this->states());
    }

    public function testAFailedEmailRetriedAfterTheListingMovedOnIsCancelled(): void
    {
        $this->wish('Moonlit Harbor');
        $this->post(1, -3, [self::opening('Moonlit Harbor')]);
        $this->pass();
        $this->mailDown = true;
        self::assertSame(WatchDelivery::EMAIL_FAILED, $this->delivery()->send($this->sendClosure(), $this->settings, 'owner@example.com', 'Test Site', '', $this->now));

        $this->mailDown = false;
        $this->post(2, -1, [new UpdateMention(UpdateMention::TAKEN, 'Moonlit Harbor', '', '', 'Moved', null)]);
        $outcome = $this->delivery()->send($this->sendClosure(), $this->settings, 'owner@example.com', 'Test Site', '', $this->now + self::HOUR);

        self::assertSame('', $outcome);
        self::assertSame(1, $this->tries, 'only the failed try');
        self::assertSame('cancelled', $this->states()[0][0]);
    }

    public function testARepeatThatSlippedThroughIsCaughtBeforeSending(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::opening('Moonlit Harbor')]);
        $this->pass();
        $this->delivery()->send($this->sendClosure(), $this->settings, 'owner@example.com', 'Test Site', '', $this->now);
        $this->post(2, -1, [self::opening('Moonlit Harbor')]);
        $this->pass();
        // As if it had been made waiting anyway.
        $this->pdo->quiet('UPDATE ' . WishlistWatchRepo::MATCHES . " SET email_state = 'waiting' WHERE wishlist_id = {$wish} AND email_state = 'not_needed'");

        $outcome = $this->delivery()->send($this->sendClosure(), $this->settings, 'owner@example.com', 'Test Site', '', $this->now);

        self::assertSame('', $outcome);
        self::assertSame([['sent', ''], ['cancelled', 'repeat']], $this->states($wish));
    }

    public function testTheEmailListsOpeningsThenAtRiskThenHowManyPossibleMatches(): void
    {
        $this->wish('Velvet Comet');
        $this->wish('Moonlit Harbor');
        $this->wish('Glass Orchard');
        $this->post(1, -3, [
            new UpdateMention(UpdateMention::AT_RISK, 'Velvet Comet', '', '', 'Overdue', '2027-01-20'),
            self::opening('Moonlit Harbor'),
            self::opening('Glass Orchard (2019)'),
        ]);
        $this->pass();

        $this->delivery()->send($this->sendClosure(), $this->settings, 'owner@example.com', 'Test Site', 'https://example.com/admin/wishlist/watcher', $this->now);

        $body = $this->sent[0]['body'];
        self::assertSame('[Test Site] Wishlist Watcher: 1 opening, 1 at risk', $this->sent[0]['subject']);
        self::assertMatchesRegularExpression('/Open now:\n- Moonlit Harbor \(TFL\): Update 1, \w+ \d+\n  \S+\n\nAt risk:\n- Velvet Comet \(TFL\): Update 1, \w+ \d+ \(until Jan 20\)\n  \S+\n\nAnd 1 possible match to look at\./', $body);
        self::assertStringStartsWith("Hi there,\n\nThe Wishlist Watcher found news about your wishes on Test Site:", $body, 'templates/email/admin-wishlist-watch.txt');

        // The next email counts only possible matches found since this one.
        $this->now += self::DAY;
        $this->wish('Paper Lantern');
        $this->post(2, -1, [self::opening('Paper Lantern')]);
        $this->pass();
        $this->delivery()->send($this->sendClosure(), $this->settings, 'owner@example.com', 'Test Site', '', $this->now);
        self::assertStringNotContainsString('possible match', $this->sent[1]['body'], 'Glass Orchard (2019) was in the last one');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private static function config(string $ownerEmail): Config
    {
        $path = tempnam(sys_get_temp_dir(), 'lstr_watchmail_');
        file_put_contents($path, '<?php return ' . var_export([
            'owner_email' => $ownerEmail, 'site_name' => 'Test Site', 'app_url' => 'https://example.com/luster', 'enth_table_prefix' => '', 'db_name' => '',
        ], true) . ';');
        $config = new Config($path);
        unlink($path);

        return $config;
    }

    private function sendClosure(): \Closure
    {
        return function (string $to, string $subject, string $body): void {
            $this->tries++;
            if ($this->mailDown) {
                throw new \RuntimeException('the mail server at owner@example.com is down');
            }
            $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        };
    }

    private function runner(): ScheduledChecks
    {
        return new ScheduledChecks(
            $this->db,
            $this->config,
            new ListingRepo($this->db, $this->config),
            new PendingItemsDigest($this->db, $this->config, false, false),
            new UpdateChecker(new SiteSettingsRepo($this->db), static fn(string $url): string => '{}'),
            send: $this->sendClosure(),
            now: fn(): int => $this->now,
            clock: static fn(): float => 0.0,
            watch: fn(bool $askPageOne, int $maxOlderPages, Deadline $deadline, \Closure $send): string
                => $this->watcher()->runAutomatic($askPageOne, $maxOlderPages, $deadline, $send),
        );
    }

    private function watcher(): WishlistWatcher
    {
        $repo  = new WishlistWatchRepo($this->db);
        $fetch = new GuardedFetch(UpdateFeeds::USER_AGENT, function (array $request): array {
            $page = preg_match('/[?&]paged=(\d+)/', $request['url'], $m) === 1 ? (int) $m[1] : 1;
            if ($page > 1) {
                return ['status' => 404, 'body' => 'Not found', 'headers' => ['HTTP/1.1 404 Not Found']];
            }

            return ['status' => 200, 'body' => $this->rss(str_contains($request['url'], 'animefanlistings') ? [] : $this->feed), 'headers' => ['HTTP/1.1 200 OK']];
        });

        return new WishlistWatcher(
            $this->db,
            new FeedRunLock($this->db, ''),
            new UpdateFeeds($this->updates, $fetch),
            $this->updates,
            $repo,
            new WishlistWatchMatcher($this->db, $repo),
            new MatchingLock($this->db, ''),
            fn(): int => $this->now,
            static fn(): float => 0.0,
            config: $this->config,
        );
    }

    private function delivery(): WatchDelivery
    {
        return new WatchDelivery($this->db, new WishlistWatchRepo($this->db), $this->updates);
    }

    /** @param list<array{id: int, subject: string}> $posts */
    private function rss(array $posts): string
    {
        $items = '';
        foreach ($posts as $post) {
            $items .= '<item><title>Movies: F/U/C/O</title>'
                . '<link>https://thefanlistings.org/updates/2026/11/' . $post['id'] . '/</link>'
                . '<pubDate>' . gmdate('D, d M Y H:i:s', $this->now - self::HOUR) . ' +0000</pubDate>'
                . '<category><![CDATA[Movies]]></category>'
                . '<guid isPermaLink="false">https://thefanlistings.org/updates/?p=' . $post['id'] . '</guid>'
                . '<content:encoded><![CDATA[<p><strong>Closed Movies (open for applications)</strong><br />'
                . htmlspecialchars($post['subject']) . '</p>]]></content:encoded></item>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
            . '<channel><title>Updates</title>' . $items . '</channel></rss>';
    }

    /** TFL's feed opens $subject in post $id. */
    private function open(int $id, string $subject): void
    {
        array_unshift($this->feed, ['id' => $id, 'subject' => $subject]);
    }

    /** @param list<UpdateMention> $mentions */
    private function post(int $id, int $daysAgo, array $mentions): void
    {
        $post = new UpdatePost('tfl', $id, 'Update ' . $id, 'https://thefanlistings.org/updates/?p=' . $id, $this->now + $daysAgo * self::DAY, ['Movies'], '<p>' . $id . '</p>');
        $this->updates->storePost($post, new PostReading($mentions, []), $this->now);
    }

    private static function opening(string $subject): UpdateMention
    {
        return new UpdateMention(UpdateMention::AVAILABLE, $subject, '', '', 'Closed Movies (open for applications)', null);
    }

    /** An automatic check's matching pass and delivery decision, without reading any feed. */
    private function pass(): void
    {
        $repo    = new WishlistWatchRepo($this->db);
        (new WishlistWatchMatcher($this->db, $repo))->match($this->now, 30, 'automatic');
        $this->delivery()->afterMatching($this->settings);
    }

    private function wish(string $subject): int
    {
        $this->db->prepare("INSERT INTO lstr_wishlist (subject, url, type, active) VALUES (?, '', 'wanted', 1)")->execute([$subject]);

        return (int) $this->pdo->lastInsertId();
    }

    private function overdueListing(): void
    {
        $this->updates->saveSetting('overdue_notify_enabled', '1');
        $this->pdo->quiet("INSERT INTO owned (listingid, title, url, status) VALUES (1, 'Moon', 'https://example.com/moon/', 2)");
        $this->pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated) VALUES (1, '2000-01-01')");
    }

    /** @return list<array{0: string, 1: string}> [email_state, cancel_reason] of every match, or one wish's, oldest first */
    private function states(?int $wish = null): array
    {
        $where = $wish === null ? '' : " WHERE wishlist_id = {$wish}";
        $rows  = $this->pdo->query('SELECT email_state, cancel_reason FROM ' . WishlistWatchRepo::MATCHES . $where . ' ORDER BY id')->fetchAll(\PDO::FETCH_NUM);

        return array_map(static fn(array $r): array => [(string) $r[0], (string) $r[1]], $rows);
    }

    private function inState(string $state): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . WishlistWatchRepo::MATCHES . " WHERE email_state = '{$state}'")->fetchColumn();
    }

    /** @return list<string> */
    private function errors(): array
    {
        return array_map('strval', $this->pdo->query('SELECT message FROM lstr_error_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private function activity(): array
    {
        return array_map('strval', $this->pdo->query('SELECT action FROM lstr_activity_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }
}
