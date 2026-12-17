<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\CountryCleanupController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Support\CountryCleanupFiles;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Clean Up Countries' pages through the real controller: what each shows and links to, the
 * backup rule (S1), the download, and that Download and Apply only use the session's own
 * preview. What a preview and Apply do is in CountryCleanupTest.
 *
 * Each runs in a process of its own: the layout includes by LUSTER_BASE.
 */
final class CountryCleanupPagesTest extends TestCase
{
    private const MEMBERS = 'https://luster.test/admin/members';
    private const AT      = self::MEMBERS . '/countries';

    private string $root;
    private Application $app;
    private TracingPdo $pdo;

    protected function setUp(): void
    {
        if (!defined('LUSTER_BASE')) {
            define('LUSTER_BASE', dirname(__DIR__, 2));
        }
        $_SESSION   = ['lstr_admin_id' => 1, 'lstr_admin_username' => 'admin'];
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_country_pages_' . uniqid('', true);
        mkdir($this->root . '/cache', 0777, true);
        file_put_contents($this->root . '/app.php', '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $this->root . '/app.php');
        $this->pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);
        foreach ([
            "CREATE TABLE owned (
                listingid INTEGER PRIMARY KEY AUTOINCREMENT, dbtable TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
                subject TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, status INTEGER NOT NULL DEFAULT 2,
                imagefile TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')",
            "INSERT INTO owned (listingid, subject, title, dbtable) VALUES (1, 'The <i>Moon</i>', 'T', 'fl_moon'), (2, 'The Sun', 'T', 'fl_sun')",
            "CREATE TABLE fl_moon (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)",
            "CREATE TABLE fl_sun (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)",
            "INSERT INTO fl_moon (email, name, country) VALUES ('a@x.test', 'Ann', 'UK'), ('b@x.test', 'Bob', '<b>UK</b>')",
            "INSERT INTO fl_sun (email, name, country) VALUES ('c@x.test', 'Cat', 'UK ')",
            'CREATE TABLE lstr_pending_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, member_email TEXT NOT NULL,
                changes TEXT NOT NULL, submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, review_state TEXT NULL, import_ref TEXT NULL)',
            'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)',
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
                action TEXT NOT NULL DEFAULT '', description TEXT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/{,cache/}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->root . '/cache');
        rmdir($this->root);
    }

    /** @runInSeparateProcess */
    public function testTheFirstPageListsWhatsSavedAndEscapesIt(): void
    {
        $page = $this->controller()->index($this->get([]), [])->getBody();

        self::assertSame(2, preg_match_all('/name="listings\[\]" value="[12]" checked/', $page), 'every listing is chosen to begin with');
        foreach (['UK', '<b>UK</b>', 'UK '] as $country) {
            self::assertStringContainsString('name="sources[]"', $page);
            self::assertStringContainsString('value="' . bin2hex($country) . '"', $page);
        }
        self::assertStringNotContainsString('<b>UK</b>', $page);
        self::assertStringNotContainsString('<i>Moon</i>', $page);
        self::assertSame(1, substr_count($page, 'Extra Space'));
        self::assertStringContainsString('<option value="United Kingdom">', $page);
        self::assertStringContainsString('<th>Rejected</th>', $page);
        self::assertFormsAreSafe($page);

        $sun = $this->controller()->index($this->get(['show' => '1', 'listings' => ['2', '999', 'x']]), [])->getBody();
        self::assertStringContainsString('value="' . bin2hex('UK ') . '"', $sun);
        self::assertStringNotContainsString('value="' . bin2hex('UK') . '"', $sun, 'only the chosen listing');
        self::assertStringContainsString('Choose at least one listing.', $this->controller()->index($this->get(['show' => '1']), [])->getBody());
    }

    /** @runInSeparateProcess */
    public function testARefusalFillsTheFormInAgain(): void
    {
        $response = $this->choose([1], ['UK'], '');

        self::assertSame(self::AT, $response->getRedirectUrl());
        $page = $this->controller()->index($this->get([]), [])->getBody();
        self::assertStringContainsString('<div class="callout callout-err">Choose the country to change them to.</div>', $page);
        self::assertMatchesRegularExpression('/value="' . bin2hex('UK') . '"[^>]* checked/', $page);
        self::assertSame(1, preg_match_all('/name="listings\[\]" value="[12]" checked/', $page), 'and the listings');

        $this->choose([1], ['UK'], 'Atlantis');
        self::assertStringContainsString('Choose the country', $this->controller()->index($this->get([]), [])->getBody());
        $this->choose([1], ['Not Saved'], 'United Kingdom');
        self::assertStringContainsString('&quot;Not Saved&quot; isn&#039;t saved', $this->controller()->index($this->get([]), [])->getBody());
        self::assertSame(self::AT, $this->controller()->showPreview($this->get([]), [])->getRedirectUrl(), 'no preview to show');
    }

    /** @runInSeparateProcess */
    public function testPreviewDownloadApply(): void
    {
        self::assertSame(self::AT . '/preview', $this->choose([1, 2], ['UK', '<b>UK</b>'], 'United Kingdom')->getRedirectUrl());
        $page = $this->controller()->showPreview($this->get([]), [])->getBody();
        self::assertStringContainsString('<strong id="country-total">2 members</strong>', $page);
        self::assertStringContainsString('&lt;b&gt;UK&lt;/b&gt;', $page);
        self::assertStringNotContainsString('<b>UK</b>', $page);
        self::assertStringContainsString("There's no undo", $page);
        self::assertStringContainsString("Luster hasn't made one in the last 24 hours.", $page);
        self::assertFormsAreSafe($page);

        $first  = $this->sent($this->download());
        $second = $this->sent($this->download());
        self::assertSame($first, $second, 'a second download sends the same list');
        self::assertStringContainsString('"a@x.test"', $first);

        // No backup: nothing happens, and the preview stays.
        $refused = $this->apply([])->getBody();
        self::assertStringContainsString('Back up first: Luster needs a backup from the last 24 hours.', $refused);
        self::assertStringContainsString('id="country-apply"', $refused);
        self::assertSame(['UK', '<b>UK</b>'], $this->countries('fl_moon'));

        // What the form says is never used.
        $result = $this->apply(['own_backup' => '1', 'target' => 'Canada', 'listings' => ['2'], 'sources' => [bin2hex('UK ')]])->getBody();
        self::assertSame(['United Kingdom', 'United Kingdom'], $this->countries('fl_moon'));
        self::assertSame(['UK '], $this->countries('fl_sun'));
        self::assertMatchesRegularExpression('/2 members\s+now have the country <strong>United Kingdom<\/strong>/', $result);
        self::assertStringNotContainsString("couldn't be changed", $result);
        self::assertStringNotContainsString('At least', $result);
        self::assertStringContainsString('<a href="' . self::MEMBERS . '" class="link">&larr; Back to Members</a>', $result);
        self::assertSame([], glob($this->root . '/cache/*'), 'the list is gone');
        self::assertSame('Changed "<b>UK</b>", "UK" to "United Kingdom" for 2 member(s) and 0 waiting update request(s)',
            $this->logged());

        self::assertSame(self::AT, $this->apply(['own_backup' => '1'])->getRedirectUrl(), 'a second Apply has nothing to use');
        self::assertStringContainsString('That preview was already applied, or is out of date. Nothing more was changed.', $this->controller()->index($this->get([]), [])->getBody());
        self::assertSame(self::AT, $this->download()->getRedirectUrl());
    }

    /** @runInSeparateProcess */
    public function testABackupFromTheLastDayCounts(): void
    {
        $this->choose([1], ['UK'], 'United Kingdom');
        $this->madeBackup(25 * 3600);
        self::assertStringContainsString('Back up first', $this->apply([])->getBody());
        self::assertSame(['UK', '<b>UK</b>'], $this->countries('fl_moon'));

        $this->madeBackup(23 * 3600);
        self::assertStringContainsString('<strong>Ready:</strong> your backup from', $this->controller()->showPreview($this->get([]), [])->getBody());
        $this->apply([]);
        self::assertSame(['United Kingdom', '<b>UK</b>'], $this->countries('fl_moon'));
    }

    /** @runInSeparateProcess */
    public function testAnHourOldPreviewStartsOverWithTheSameChoices(): void
    {
        $this->choose([1], ['UK'], 'United Kingdom');
        self::assertStringContainsString('Open Your Last Preview', $this->controller()->index($this->get([]), [])->getBody());
        $_SESSION['lstr_country_preview']['time'] -= 3601;
        self::assertStringNotContainsString('Open Your Last Preview', $this->controller()->index($this->get([]), [])->getBody());

        self::assertSame(self::AT, $this->controller()->showPreview($this->get([]), [])->getRedirectUrl());
        $page = $this->controller()->index($this->get([]), [])->getBody();
        self::assertStringContainsString('This preview is over an hour old.', $page);
        self::assertMatchesRegularExpression('/value="' . bin2hex('UK') . '"[^>]* checked/', $page);
        self::assertStringContainsString('<option value="United Kingdom" selected>', $page);
        self::assertSame([], glob($this->root . '/cache/*'));
    }

    /** @runInSeparateProcess */
    public function testAnythingChangedShowsTheNewPreviewAndChangesNothing(): void
    {
        $this->choose([1, 2], ['UK'], 'United Kingdom');
        $this->pdo->quiet("INSERT INTO fl_sun (email, name, country) VALUES ('new@x.test', 'New', 'UK')");

        $page = $this->apply(['own_backup' => '1'])->getBody();

        self::assertStringContainsString('Something changed since your preview, so nothing was changed yet.', $page);
        self::assertStringContainsString('<strong id="country-total">2 members</strong>', $page);
        self::assertSame(['UK', '<b>UK</b>'], $this->countries('fl_moon'));
        self::assertStringContainsString('"new@x.test"', $this->sent($this->download()), 'the new list');
        $this->apply(['own_backup' => '1']);
        self::assertSame(['UK ', 'United Kingdom'], $this->countries('fl_sun'));
    }

    /** @runInSeparateProcess */
    public function testAPageShowingAnOlderPreviewCantDownloadOrApplyTheNewOne(): void
    {
        $this->choose([1], ['UK'], 'United Kingdom');
        $first = $this->revision();
        $page  = $this->controller()->showPreview($this->get([]), [])->getBody();
        self::assertStringContainsString('/admin/members/countries/download?preview=' . $first . '"', $page);
        self::assertMatchesRegularExpression('/id="country-apply">.*?<input type="hidden" name="preview" value="' . $first . '">/s', $page);

        // Another tab previews something else.
        $this->choose([2], ['UK '], 'Canada');
        self::assertNotSame($first, $this->revision());
        self::assertSame(self::AT . '/preview', $this->apply(['own_backup' => '1'], $first)->getRedirectUrl());
        $page = $this->controller()->showPreview($this->get([]), [])->getBody();
        self::assertStringContainsString('That page was showing an older preview, so nothing was changed.', $page);
        self::assertStringContainsString('<strong>Canada</strong>', $page, 'the newest one is shown');
        self::assertSame(self::AT . '/preview', $this->download($first)->getRedirectUrl());
        self::assertStringContainsString("so its list wasn&#039;t downloaded", $this->controller()->showPreview($this->get([]), [])->getBody());
        foreach (['', ['x'], 'x'] as $bad) {
            self::assertSame(self::AT . '/preview', $this->controller()->apply($this->post(['own_backup' => '1', 'preview' => $bad]), [])->getRedirectUrl());
        }
        self::assertSame(self::AT . '/preview', $this->controller()->apply($this->post(['own_backup' => '1']), [])->getRedirectUrl(), 'nor without one');
        self::assertSame([['UK', '<b>UK</b>'], ['UK ']], [$this->countries('fl_moon'), $this->countries('fl_sun')]);

        $this->apply(['own_backup' => '1']);
        self::assertSame(['Canada'], $this->countries('fl_sun'), 'the newest one still works');
    }

    /** @runInSeparateProcess */
    public function testAPreviewMadeAgainByApplyIsANewOneToo(): void
    {
        $this->choose([1, 2], ['UK'], 'United Kingdom');
        $first = $this->revision();
        $this->pdo->quiet("INSERT INTO fl_sun (email, name, country) VALUES ('new@x.test', 'New', 'UK')");

        $page = $this->apply(['own_backup' => '1'])->getBody();
        self::assertNotSame($first, $this->revision());
        self::assertStringContainsString('name="preview" value="' . $this->revision() . '"', $page);

        // The page from before it is still open in another tab.
        self::assertSame(self::AT . '/preview', $this->apply(['own_backup' => '1'], $first)->getRedirectUrl());
        self::assertSame(self::AT . '/preview', $this->download($first)->getRedirectUrl());
        self::assertSame(['UK', '<b>UK</b>'], $this->countries('fl_moon'));
    }

    /** @runInSeparateProcess */
    public function testWhatATableWithoutTransactionsKeptIsCounted(): void
    {
        foreach (range(1, 4) as $i) {
            $this->pdo->quiet("INSERT INTO fl_sun (email, name, country) VALUES ('s{$i}@x.test', 'S', 'UK')");
        }
        $this->choose([2], ['UK'], 'United Kingdom');
        ini_set('error_log', $this->root . '/errors.log');
        $this->pdo->quiet("CREATE TRIGGER stop BEFORE UPDATE ON fl_sun WHEN OLD.email = 's4@x.test' BEGIN SELECT RAISE(ABORT, 'locked'); END");
        $this->pdo->noTransactions = true;

        $result = $this->apply(['own_backup' => '1'])->getBody();
        self::assertMatchesRegularExpression('/\s3 members\s+now have the country/', $result);
        self::assertStringContainsString('<td data-label="Changed">3</td>', $result);
        self::assertStringEndsWith(' for 3 member(s) and 0 waiting update request(s)', $this->logged());
    }

    /** @runInSeparateProcess */
    public function testANumberThatCouldBeHigherSaysSo(): void
    {
        $this->pdo->quiet("INSERT INTO fl_sun (email, name, country) VALUES ('s1@x.test', 'S', 'UK'), ('s2@x.test', 'S', 'UK')");
        $this->choose([2], ['UK'], 'United Kingdom');
        ini_set('error_log', $this->root . '/errors.log');
        $this->pdo->quiet("CREATE TRIGGER stop BEFORE UPDATE ON fl_sun WHEN OLD.email = 's2@x.test' BEGIN SELECT RAISE(ABORT, 'locked'); END");
        $this->pdo->failOn = '/COUNT\(\*\) FROM fl_sun\s+WHERE country COLLATE BINARY/';

        $result = $this->apply(['own_backup' => '1'])->getBody();
        self::assertMatchesRegularExpression('/At least 0 members\s+now have the country/', $result);
        self::assertStringContainsString('<td data-label="Changed">At least 0</td>', $result);
        self::assertStringEndsWith(' for at least 0 member(s) and 0 waiting update request(s)', $this->logged());
    }

    /** @runInSeparateProcess */
    public function testAfterARollbackThatFailsNothingMoreIsWritten(): void
    {
        $this->pdo->quiet("INSERT INTO fl_sun (email, name, country) VALUES ('s1@x.test', 'S', 'UK'), ('s2@x.test', 'S', 'UK')");
        $this->choose([2], ['UK'], 'United Kingdom');
        ini_set('error_log', $this->root . '/errors.log');
        $this->pdo->quiet("CREATE TRIGGER stop BEFORE UPDATE ON fl_sun WHEN OLD.email = 's2@x.test' BEGIN SELECT RAISE(ABORT, 'locked'); END");
        $this->pdo->failRollBack = true;

        $result = $this->apply(['own_backup' => '1'])->getBody();
        self::assertStringContainsString("Some of it couldn't be changed.", $result);
        self::assertStringContainsString('<td data-label="Changed">At least 0</td>', $result);
        self::assertSame([], $this->pdo->statementsMatching('/INSERT INTO lstr_activity_log/'), 'no Activity Log line, which would be lost');
    }

    /** @runInSeparateProcess */
    public function testADownloadHoldsTheListUntilItsSent(): void
    {
        $this->choose([1], ['UK'], 'United Kingdom');
        $download = $this->download();

        self::assertSame(self::AT . '/preview', $this->apply(['own_backup' => '1'])->getRedirectUrl());
        self::assertStringContainsString('used in another tab', $this->controller()->showPreview($this->get([]), [])->getBody());
        self::assertSame(['UK', '<b>UK</b>'], $this->countries('fl_moon'));

        self::assertStringContainsString('"a@x.test"', $this->sent($download));
        $this->apply(['own_backup' => '1']);
        self::assertSame(['United Kingdom', '<b>UK</b>'], $this->countries('fl_moon'));
    }

    /** @runInSeparateProcess */
    public function testANewPreviewReplacesTheOldOneAndRemembersItsSpellings(): void
    {
        $this->choose([1, 2], ['UK', 'UK '], 'United Kingdom');
        $old = glob($this->root . '/cache/*.csv');
        // A run cut short: "UK" is done, "UK " isn't. The same choices are sent again.
        $this->pdo->quiet("UPDATE fl_moon SET country = 'United Kingdom' WHERE country = 'UK'");
        self::assertSame(self::AT . '/preview', $this->choose([1, 2], ['UK', 'UK '], 'United Kingdom')->getRedirectUrl());

        $now = glob($this->root . '/cache/*.csv');
        self::assertCount(1, $now, 'one list at a time');
        self::assertNotSame($old, $now);
        self::assertStringContainsString('1 member<', $this->controller()->showPreview($this->get([]), [])->getBody());
        self::assertSame(self::AT, $this->choose([1, 2], ['UK', 'UK '], 'Canada')->getRedirectUrl(), 'only for the same country');
    }

    /** @runInSeparateProcess */
    public function testSkippedListingsAndFailuresAreNamed(): void
    {
        $this->pdo->quiet("INSERT INTO owned (listingid, subject, title, dbtable) VALUES (3, 'Moon Too', 'T', 'fl_moon')");
        $this->pdo->quiet("INSERT INTO fl_sun (email, name, country) VALUES ('d@x.test', 'Dee', 'UK')");
        $this->choose([1, 2], ['UK'], 'United Kingdom');

        $page = $this->controller()->showPreview($this->get([]), [])->getBody();
        self::assertStringContainsString('The &lt;i&gt;Moon&lt;/i&gt; (1 change left out): Its members are shared with Moon Too, which you didn&#039;t choose.', $page);

        ini_set('error_log', $this->root . '/errors.log');
        $this->pdo->quiet("CREATE TRIGGER stop BEFORE UPDATE ON fl_sun BEGIN SELECT RAISE(ABORT, 'locked'); END");
        $result = $this->apply(['own_backup' => '1'])->getBody();
        self::assertStringContainsString("Some of it couldn't be changed.", $result);
        self::assertStringContainsString('The Sun: Luster had to stop partway', $result);
        self::assertStringContainsString('Run It Again', $result);
    }

    /** @runInSeparateProcess */
    public function testOtherStreamedFilesAreStillDeleted(): void
    {
        $path = $this->root . '/once.zip';
        file_put_contents($path, 'zip');
        self::assertSame('zip', $this->sent(Response::streamFile($path, 'once.zip', 'application/zip')));
        self::assertFileDoesNotExist($path);
    }

    /** @runInSeparateProcess */
    public function testTheSweepRunsOnAdminPagesAndInCron(): void
    {
        $base = dirname(__DIR__, 2);
        self::assertStringContainsString('$this->removeExpiredCountryLists();', (string) file_get_contents($base . '/src/Core/Application.php'));
        self::assertStringContainsString('$app->removeExpiredCountryLists();', (string) file_get_contents($base . '/public/cron.php'));

        // The real one, on a Luster folder of its own.
        mkdir($this->root . '/storage/cache', 0777, true);
        $list = $this->root . '/storage/cache/country_cleanup_' . str_repeat('a', 32) . '.csv';
        file_put_contents($list, 'x');
        touch($list, time() - 7200);
        (new Application($this->root, $this->root . '/app.php'))->removeExpiredCountryLists();
        self::assertSame([], glob($this->root . '/storage/cache/*'));
        rmdir($this->root . '/storage/cache');
        rmdir($this->root . '/storage');
    }

    // ------------------------------------------------------------------

    private function controller(): CountryCleanupController
    {
        return new CountryCleanupController($this->app, new CountryCleanupFiles($this->root . '/cache'));
    }

    /** @param list<int> $listings @param list<string> $sources */
    private function choose(array $listings, array $sources, string $target): Response
    {
        return $this->controller()->preview($this->post([
            'listings' => array_map('strval', $listings), 'sources' => array_map('bin2hex', $sources), 'target' => $target,
        ]), []);
    }

    /**
     * Presses Apply on the page showing the kept preview, or on an older one: its revision.
     *
     * @param array<string, mixed> $body
     */
    private function apply(array $body, ?string $revision = null): Response
    {
        return $this->controller()->apply($this->post($body + ['preview' => $revision ?? $this->revision()]), []);
    }

    private function download(?string $revision = null): Response
    {
        return $this->controller()->download($this->get(['preview' => $revision ?? $this->revision()]), []);
    }

    private function revision(): string
    {
        return (string) ($_SESSION['lstr_country_preview']['revision'] ?? '');
    }

    private function logged(): string
    {
        return (string) $this->pdo->query("SELECT description FROM lstr_activity_log WHERE action = 'members.clean_countries'")->fetchColumn();
    }

    private function sent(Response $response): string
    {
        ob_start();
        $response->send();

        return (string) ob_get_clean();
    }

    private function madeBackup(int $secondsAgo): void
    {
        $this->pdo->quietWith("INSERT OR REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES ('backup_checked_database', ?)",
            [json_encode(['at' => time() - $secondsAgo, 'bytes' => 1000])]);
    }

    /** Every POST form carries the token, and nothing on the page is an inline script. */
    private static function assertFormsAreSafe(string $page): void
    {
        $inner = substr($page, (int) strpos($page, 'page-content'));
        preg_match_all('#<form method="POST".*?</form>#s', $inner, $forms);
        self::assertNotSame([], $forms[0]);
        foreach ($forms[0] as $form) {
            self::assertStringContainsString('name="_csrf"', $form);
        }
        self::assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+=/', $inner);
    }

    /** @return list<string> */
    private function countries(string $table): array
    {
        return array_column($this->pdo->query("SELECT country FROM {$table} ORDER BY email")->fetchAll(), 'country');
    }

    /** @param array<string, mixed> $query */
    private function get(array $query): Request
    {
        return new Request($query, [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
    }
}
