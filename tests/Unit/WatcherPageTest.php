<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Wishlist\Controllers\WatcherController;
use Luster\Addons\Wishlist\Controllers\WishlistAdminController;
use Luster\Addons\Wishlist\Watcher\WatchMatchRules;
use Luster\Addons\Wishlist\Watcher\WishlistWatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchMatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchRepo;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Wishlist Watcher, unit W2c2: the page's actions (real controller, TracingPdo), the
 * page itself (drawn from prepared data), and the Wishlist form's Also known as box
 * with the match on save. Check Now is only run where it stops before asking anyone
 * for anything (off, or too soon); WishlistWatcherTest covers real runs.
 */
final class WatcherPageTest extends TestCase
{
    private const PAGE = 'https://luster.test/admin/wishlist/watcher';

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private Application $app;

    private TracingPdo $pdo;

    private Database $db;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        $cfg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_watcher_page_' . uniqid('', true) . '.php';
        file_put_contents($cfg, '<?php return ' . var_export(['app_url' => 'https://luster.test', 'db_name' => 'luster_test', 'owner_email' => 'owner@x.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $cfg);
        unlink($cfg);

        $this->pdo = TracingPdo::memory();
        foreach (array_filter(array_map('trim', explode(';', NetworkUpdatesTables::DDL . ';' . NetworkUpdatesTables::WISHLIST_DDL))) as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->pdo->quiet("CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)");
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->app->getDatabase(), $this->pdo);
        $this->db = $this->app->getDatabase();
    }

    protected function tearDown(): void
    {
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    // -----------------------------------------------------------------------
    // Actions
    // -----------------------------------------------------------------------

    public function testCheckNowWhileOffAsksNobodyAndSaysSo(): void
    {
        $response = $this->watcherPost('checkNow', []);

        self::assertSame(self::PAGE, $response->getRedirectUrl());
        self::assertSame('The Wishlist Watcher is off. Switch it on below to check.', $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame(0, $this->rowCount('lstr_network_update_posts'));
    }

    public function testCheckNowTooSoonSaysWhenTheLastOneStarted(): void
    {
        $updates = new NetworkUpdatesRepo($this->db);
        $updates->saveSetting(WishlistWatcher::ENABLED, '1');
        $updates->saveSetting(WishlistWatcher::LAST_ATTEMPT, (string) (time() - 30));

        $this->watcherPost('checkNow', []);

        self::assertStringStartsWith('A check started at ', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertStringEndsWith('. Please wait two minutes between checks.', (string) $_SESSION['lstr_flash_error']);
    }

    public function testSettingsSwitchTheWatcherOnAndOffAndKeepOnlyAllowedValues(): void
    {
        $this->watcherPost('settings', ['enabled' => '1', 'every' => '24', 'days' => '7', 'email_open' => '1']);

        $settings = $this->watcher()->settings();
        self::assertTrue($settings['enabled']);
        self::assertSame(24, $settings['every']);
        self::assertSame(30, $settings['days'], '7 is not a choice');
        self::assertTrue($settings['email_open']);
        self::assertFalse($settings['email_risk'], 'an unticked box is off');
        self::assertSame('The Wishlist Watcher is on. Press Check Now for a first look.', $_SESSION['lstr_flash_success'] ?? null);

        $this->watcherPost('settings', ['every' => '24', 'days' => '30']);
        self::assertFalse($this->watcher()->settings()['enabled']);
        self::assertSame(['wishlist.watcher_on', 'wishlist.watcher_off'], $this->activity());
    }

    public function testSeenDismissThisIsItAndNotThis(): void
    {
        $sure     = $this->wish('Velvet Comet');
        $possible = $this->wish('Moonlit Harbor');
        $another  = $this->wish('Glass Orchard');
        $this->post([self::mention('Velvet Comet'), self::mention('Moonlit Harbor (2019)'), self::mention('Glass Orchard (Band)')]);
        $this->match();

        $this->watcherPost('seen', ['match_ids' => [(string) $this->matchIdFor($sure), 'x']]);
        self::assertSame('Marked 1 match seen.', $_SESSION['lstr_flash_success'] ?? null);

        $this->watcherPost('dismiss', ['match_ids' => [(string) $this->matchIdFor($sure)]]);
        self::assertSame('Dismissed 1 match. It stays in History.', $_SESSION['lstr_flash_success'] ?? null);

        $this->watcherPost('thisIsIt', ['match_id' => (string) $this->matchIdFor($possible)]);
        self::assertStringStartsWith('Saved as one of the wish\'s other names.', (string) ($_SESSION['lstr_flash_success'] ?? ''));
        self::assertSame(WatchMatchRules::ALIAS, $this->kindOf($this->matchIdFor($possible)));

        $this->watcherPost('notThis', ['match_id' => (string) $this->matchIdFor($another)]);
        self::assertSame('Saved: that name is never this wish.', $_SESSION['lstr_flash_success'] ?? null);

        unset($_SESSION['lstr_flash_success']);
        $this->watcherPost('notThis', ['match_id' => (string) $this->matchIdFor($sure)]);
        self::assertSame('That match isn\'t a possible one any more, so nothing was changed.', $_SESSION['lstr_flash_error'] ?? null);
    }

    // -----------------------------------------------------------------------
    // The page
    // -----------------------------------------------------------------------

    public function testThePageWhileOffExplainsAndOffersOnlyTheSwitch(): void
    {
        $html = self::draw(self::pageVars(['settings' => ['enabled' => false] + self::settings()]));

        self::assertStringContainsString('The watcher is off.', $html);
        self::assertStringContainsString('thefanlistings.org', $html);
        self::assertStringNotContainsString('/watcher/check-now', $html, 'no Check Now button');
        self::assertStringNotContainsString('/watcher/all-seen', $html);
        self::assertStringContainsString('name="enabled" value="1">', $html, 'the switch, unticked');
    }

    public function testThePageShowsEachListEscapedWithItsOwnForms(): void
    {
        $row = [
            'match_id' => 7, 'wish_id' => 1, 'wish_subject' => 'Velvet <b>Comet</b>', 'kind' => WatchMatchRules::NAME, 'new' => true,
            'status' => UpdateMention::AVAILABLE, 'subject' => 'Velvet <b>Comet</b>', 'link_url' => 'javascript:alert(1)', 'group_label' => 'Musicians',
            'section' => 'Closed', 'deadline' => null, 'network' => 'tfl', 'post_title' => 'Movies: F/U/C/O', 'post_url' => 'https://thefanlistings.org/updates/?p=1',
            'published_at' => 1_800_000_000,
        ];
        $risk = ['match_id' => 8, 'status' => UpdateMention::AT_RISK, 'section' => 'Overdue', 'deadline' => '2027-01-20', 'new' => false, 'network' => 'tafl'] + $row;
        $html = self::draw(self::pageVars([
            'lists' => [
                'open'         => [$row],
                'at_risk'      => [$risk],
                'worth_a_look' => [['wish_id' => 2, 'wish_subject' => 'Harbor', 'matches' => [['match_id' => 9, 'subject' => 'Harbor Lights'] + $row], 'more' => 3]],
                'history'      => [['wish_id' => 1, 'wish_subject' => 'Velvet Comet', 'identity_key' => 'k', 'network' => 'tfl', 'subject' => 'Velvet Comet', 'mentions' => [
                    ['status' => UpdateMention::TAKEN, 'section' => 'Moved', 'withdrawn' => true, 'post_url' => 'https://thefanlistings.org/updates/?p=2', 'published_at' => 1_800_100_000] + $row,
                ]]],
            ],
            'unrecognised' => [['network' => 'tfl', 'title' => 'Odd post', 'url' => 'https://thefanlistings.org/updates/?p=3', 'published_at' => 1_800_000_000, 'heading' => 'Mystery <i>Section</i>']],
        ]));

        self::assertStringContainsString('Velvet &lt;b&gt;Comet&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>Comet</b>', $html);
        self::assertStringNotContainsString('javascript:', $html, 'only http and https become links');
        self::assertStringContainsString('<span class="badge badge-pending">New</span>', $html);
        self::assertStringContainsString('Overdue &middot; Jan 20, 2027', $html, 'dates follow Settings > Date Format');
        self::assertStringContainsString('and 3 more for Harbor', $html);
        self::assertStringContainsString('taken out of the post since', $html);
        self::assertStringContainsString('&ldquo;Mystery &lt;i&gt;Section&lt;/i&gt;&rdquo;', $html);

        // Every button names a form of its own, each with the token.
        preg_match_all('#<button type="submit" form="(ww-form-\d+)"#', $html, $buttons);
        preg_match_all('#<form method="POST" action="https://luster.test/admin/wishlist/watcher/([a-z-]+)" id="(ww-form-\d+)" hidden><input type="hidden" name="_csrf" value="tok&amp;en">#', $html, $forms);
        self::assertNotEmpty($buttons[1]);
        self::assertSame($buttons[1], $forms[2], 'one form per button, in order');
        self::assertSame(['check-now', 'all-seen', 'seen', 'dismiss', 'dismiss', 'this-is-it', 'not-this'], $forms[1], 'the status card first, then the lists');
        self::assertStringContainsString('name="match_ids[]" value="7"', $html);
        self::assertStringContainsString('name="match_id" value="9"', $html);
    }

    public function testTheBlankContactEmailWarningShowsOnlyWhenItsBlank(): void
    {
        self::assertStringContainsString('No email can go out until there&#039;s a Contact Email', str_replace("'", '&#039;', self::draw(self::pageVars(['contact_email_blank' => true]))));
        self::assertStringNotContainsString('No email can go out', self::draw(self::pageVars([])));
    }

    // -----------------------------------------------------------------------
    // The Wishlist form
    // -----------------------------------------------------------------------

    public function testSavingAWishWithTheWatcherOnSavesItsOtherNamesAndSaysWhatWasFound(): void
    {
        (new NetworkUpdatesRepo($this->db))->saveSetting(WishlistWatcher::ENABLED, '1');
        $this->post([self::mention('Moon Harbour')]);

        $response = (new WishlistAdminController($this->app))->add($this->request(['subject' => 'Moonlit Harbor', 'type' => 'wanted', 'active' => '1', 'also_known_as' => "Moon Harbour\n\n  Moon Harbour \nMoonlit Bay"]), []);

        self::assertSame('https://luster.test/admin/wishlist', $response->getRedirectUrl());
        self::assertSame('Wishlist entry added. The watcher found 1 recent update about this subject.', $_SESSION['lstr_flash_success'] ?? null);
        $id = (int) $this->pdo->query('SELECT id FROM lstr_wishlist')->fetchColumn();
        self::assertSame(['Moon Harbour', 'Moonlit Bay'], (new WishlistWatchRepo($this->db))->namesFor([$id])[$id]['alias']);
        self::assertSame([[WatchMatchRules::ALIAS, true]], array_map(static fn(array $r): array => [(string) $r[0], $r[1] !== null], $this->pdo->query('SELECT kind, seen_at FROM lstr_wishlist_watch_matches')->fetchAll(\PDO::FETCH_NUM)), 'matched, and seen');
    }

    public function testWithTheWatcherOffTheBoxIsLeftAloneAndNothingIsMatched(): void
    {
        $this->post([self::mention('Moonlit Harbor')]);
        $id = $this->wish('Moonlit Harbor');
        (new WishlistWatchRepo($this->db))->addName($id, 'Moon Harbour', WishlistWatchRepo::ALIAS, time());

        (new WishlistAdminController($this->app))->edit($this->request(['subject' => 'Moonlit Harbor', 'type' => 'wanted', 'active' => '1', 'also_known_as' => '']), ['id' => (string) $id]);

        self::assertSame('Wishlist entry updated.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame(['Moon Harbour'], (new WishlistWatchRepo($this->db))->namesFor([$id])[$id]['alias'], 'kept');
        self::assertSame(0, $this->rowCount('lstr_wishlist_watch_matches'));
    }

    public function testAFormWithoutTheBoxKeepsTheNamesEvenWithTheWatcherOn(): void
    {
        (new NetworkUpdatesRepo($this->db))->saveSetting(WishlistWatcher::ENABLED, '1');
        $id = $this->wish('Moonlit Harbor');
        (new WishlistWatchRepo($this->db))->addName($id, 'Moon Harbour', WishlistWatchRepo::ALIAS, time());

        (new WishlistAdminController($this->app))->edit($this->request(['subject' => 'Moonlit Harbor', 'type' => 'wanted', 'active' => '1']), ['id' => (string) $id]);

        self::assertSame(['Moon Harbour'], (new WishlistWatchRepo($this->db))->namesFor([$id])[$id]['alias'], 'opened while the watcher was off: no box sent, nothing wiped');
    }

    public function testAnUnchangedEditKeepsEveryNameHoweverMany(): void
    {
        (new NetworkUpdatesRepo($this->db))->saveSetting(WishlistWatcher::ENABLED, '1');
        $id    = $this->wish('Moonlit Harbor');
        $names = new WishlistWatchRepo($this->db);
        for ($i = 1; $i <= 21; $i++) {
            $names->addName($id, 'Harbor ' . $i, WishlistWatchRepo::ALIAS, time());
        }
        // What the edit form shows, sent back as it is.
        $shown = (new \ReflectionMethod(WishlistAdminController::class, 'watcherFields'))->invoke(new WishlistAdminController($this->app), null, $id);

        (new WishlistAdminController($this->app))->edit($this->request(['subject' => 'Moonlit Harbor', 'type' => 'wanted', 'active' => '1', 'also_known_as' => $shown['also_known_as']]), ['id' => (string) $id]);

        self::assertCount(21, $names->namesFor([$id])[$id]['alias']);
    }

    public function testWhenTheNamesCantBeReadTheBoxIsLeftOffSoNothingIsWiped(): void
    {
        (new NetworkUpdatesRepo($this->db))->saveSetting(WishlistWatcher::ENABLED, '1');
        $id = $this->wish('Moonlit Harbor');
        (new WishlistWatchRepo($this->db))->addName($id, 'Moon Harbour', WishlistWatchRepo::ALIAS, time());
        $this->pdo->failOn    = '/^SELECT wishlist_id, name, kind FROM lstr_wishlist_watch_names/';
        $this->pdo->failTimes = 1;

        $shown = (new \ReflectionMethod(WishlistAdminController::class, 'watcherFields'))->invoke(new WishlistAdminController($this->app), null, $id);
        self::assertSame(['watcher_on' => false, 'also_known_as' => ''], $shown, 'no box at all');

        // The form without the box, saved.
        (new WishlistAdminController($this->app))->edit($this->request(['subject' => 'Moonlit Harbor', 'type' => 'wanted', 'active' => '1']), ['id' => (string) $id]);
        self::assertSame(['Moon Harbour'], (new WishlistWatchRepo($this->db))->namesFor([$id])[$id]['alias']);
    }

    public function testTheStatusCardSaysWhenReadingStoppedShortOfTheLookBack(): void
    {
        $now     = 1_800_200_000;
        $network = static fn(?int $reached): array => ['ok_at' => $now - 600, 'failed_at' => null, 'error' => '', 'cut_off' => false, 'reached' => $reached];

        $short = self::draw(self::pageVars(['networks' => ['tfl' => $network($now - 86400), 'tafl' => $network($now - 40 * 86400)]]));
        self::assertStringContainsString('updates read only go back to ' . date('M j, Y', $now - 86400) . ', less than the 30 days the watcher looks back.', $short);
        self::assertSame(1, substr_count($short, 'updates read only go back to'), 'TAFL reached the look-back');

        // The edges, for the 30-day look-back: 30 days or more read is enough, and so is a
        // shortfall of under a day; a day and a half short isn't.
        foreach (['exactly 30 days' => [30 * 86400, false], 'a little more' => [(int) (30.1 * 86400), false],
                  'half a day short' => [(int) (29.5 * 86400), false], 'a day and a half short' => [(int) (28.5 * 86400), true]] as $case => [$back, $warns]) {
            $html = self::draw(self::pageVars(['networks' => ['tfl' => $network($now - $back)]]));
            self::assertSame($warns, str_contains($html, 'updates read only go back to'), $case);
        }

        $catching = self::draw(self::pageVars(['networks' => ['tfl' => $network($now - 86400)], 'settings' => ['catching_up' => true] + self::settings()]));
        self::assertStringContainsString('Reading older updates: back to', $catching);
        self::assertStringNotContainsString('updates read only go back to', $catching, 'still reading: said the other way');
    }

    public function testTheBoxShowsOnlyWhileTheWatcherIsOn(): void
    {
        $form = static function (array $vars): string {
            return (static function (array $lusterVars): string {
                extract($lusterVars);
                ob_start();
                include dirname(__DIR__, 2) . '/templates/admin/addons/wishlist/add.php';
                return (string) ob_get_clean();
            })($vars + ['entry' => null, 'old' => [], 'error' => '', 'base_url' => 'https://luster.test', 'csrf_token' => 't',
                'tfl_cats' => [], 'tafl_cats' => [], 'custom_networks' => [], 'custom_cats' => []]);
        };

        $on = $form(['watcher_on' => true, 'also_known_as' => "Moon <Harbour>\nBay"]);
        self::assertStringContainsString('name="also_known_as"', $on);
        self::assertStringContainsString('>Moon &lt;Harbour&gt;' . "\n" . 'Bay</textarea>', $on);
        self::assertStringNotContainsString('name="also_known_as"', $form(['watcher_on' => false, 'also_known_as' => '']));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @param array<string, mixed> $body */
    private function watcherPost(string $action, array $body): Response
    {
        return (new WatcherController($this->app))->{$action}($this->request($body), []);
    }

    /** @param array<string, mixed> $body */
    private function request(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []);
    }

    private function watcher(): WishlistWatcher
    {
        return WishlistWatcher::for($this->db, $this->app->getConfig());
    }

    private function wish(string $subject): int
    {
        $this->db->prepare("INSERT INTO lstr_wishlist (subject, url, type, active) VALUES (?, '', 'wanted', 1)")->execute([$subject]);

        return (int) $this->pdo->lastInsertId();
    }

    private static function mention(string $subject): UpdateMention
    {
        return new UpdateMention(UpdateMention::AVAILABLE, $subject, '', '', 'Closed Movies (open for applications)', null);
    }

    /** @param list<UpdateMention> $mentions */
    private function post(array $mentions): void
    {
        $post = new UpdatePost('tfl', 501, 'Update 501', 'https://thefanlistings.org/updates/?p=501', time() - 86400, ['Movies'], '<p>501</p>');
        (new NetworkUpdatesRepo($this->db))->storePost($post, new PostReading($mentions, []), time());
    }

    private function match(): void
    {
        $repo = new WishlistWatchRepo($this->db);
        (new WishlistWatchMatcher($this->db, $repo))->match(time(), 30, 'automatic');
    }

    private function matchIdFor(int $wish): int
    {
        return (int) $this->pdo->query("SELECT id FROM lstr_wishlist_watch_matches WHERE wishlist_id = {$wish} ORDER BY id LIMIT 1")->fetchColumn();
    }

    private function kindOf(int $matchId): string
    {
        return (string) $this->pdo->query("SELECT kind FROM lstr_wishlist_watch_matches WHERE id = {$matchId}")->fetchColumn();
    }

    private function rowCount(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    /** @return list<string> */
    private function activity(): array
    {
        return array_map('strval', $this->pdo->query('SELECT action FROM lstr_activity_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return array<string, mixed> */
    private static function settings(): array
    {
        return ['enabled' => true, 'every' => 12, 'days' => 30, 'email_open' => true, 'email_risk' => true, 'last_attempt' => null, 'last_success' => null, 'catching_up' => false];
    }

    /** @param array<string, mixed> $over */
    private static function pageVars(array $over): array
    {
        return $over + [
            'settings' => self::settings(), 'networks' => ['tfl' => ['ok_at' => null, 'failed_at' => null, 'error' => '', 'cut_off' => false, 'reached' => null]],
            'lists' => ['open' => [], 'at_risk' => [], 'worth_a_look' => [], 'history' => []], 'unrecognised' => [], 'watching' => 3,
            'now' => 1_800_200_000, 'contact_email_blank' => false, 'success' => '', 'error' => '',
            'base_url' => 'https://luster.test', 'csrf_token' => 'tok&en',
            'admin_date_format' => 'M j, Y', 'admin_time_format' => 'g:i a',
        ];
    }

    /** @param array<string, mixed> $vars */
    private static function draw(array $vars): string
    {
        return (static function (array $lusterVars): string {
            extract($lusterVars);
            ob_start();
            include dirname(__DIR__, 2) . '/templates/admin/addons/wishlist/watcher.php';
            return (string) ob_get_clean();
        })($vars);
    }

}
