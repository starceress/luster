<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimAddon;
use Luster\Controllers\Admin\EmailPasswordController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\EmailPasswordReminder;
use Luster\Support\EmailTemplateChanges;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The reminder, what it says about each saved email, and the actions behind it,
 * through the real controller.
 */
final class EmailPasswordReminderTest extends TestCase
{
    private const LISTING = 7;

    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_reminder_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            "CREATE TABLE lstr_email_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL, UNIQUE (fanlisting_id, type))",
            "CREATE TABLE lstr_email_template_revisions (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
                had_row INTEGER NOT NULL DEFAULT 1, enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL,
                left_fingerprint TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE owned (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 1, opened TEXT NULL, description TEXT NOT NULL DEFAULT '',
                image TEXT NOT NULL DEFAULT '', dbtable TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '')",
            "CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)",
            "CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, form_url_join TEXT NULL, form_url_update TEXT NULL, form_url_reset TEXT NULL,
                form_url_codes_submit TEXT NULL, codes_submit_enabled INTEGER NULL, db_host TEXT NULL, db_name TEXT NULL, db_user TEXT NULL, db_pass TEXT NULL, country_field_enabled INTEGER NULL)",
            "CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, version TEXT NOT NULL DEFAULT '1.0.0', installed_at TEXT NULL)",
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL, description TEXT NOT NULL,
                ip_address TEXT NOT NULL DEFAULT '', created_at TEXT NULL)",
        ] as $ddl) {
            $this->pdo->quiet($ddl);
        }

        $this->pdo->quiet("INSERT INTO owned (id, subject, title, url, dbtable) VALUES (" . self::LISTING . ", 'The Moon', 'Moon', 'https://fans.test/moon/', 'fl_moon')");
    }

    protected function tearDown(): void
    {
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    private function seed(int $scope, string $type, string $subject, string $body, int $enabled = 1): void
    {
        $this->pdo->prepare('INSERT INTO lstr_email_templates (fanlisting_id, type, subject, body, enabled) VALUES (?, ?, ?, ?, ?)')
            ->execute([$scope, $type, $subject, $body, $enabled]);
    }

    private function reminder(): EmailPasswordReminder
    {
        return EmailPasswordReminder::for($this->app);
    }

    /** @return array<string, array{0: int, 1: string, 2: string, 3: string}> */
    public static function savedEmails(): array
    {
        $listing = self::LISTING;

        return [
            'global join'                  => [0, 'join', 'Pass: {fan_password}', EmailPasswordReminder::SENDS_PASSWORD],
            'a listing\'s join'            => [$listing, 'join', 'Pass: {fan_password}', EmailPasswordReminder::SENDS_PASSWORD],
            'collective KIM sign-up'       => [-1, 'kim_signup', 'Pass: {kim_password}', EmailPasswordReminder::SENDS_PASSWORD],
            'approval has no password'     => [0, 'approve', 'Pass: {fan_password}', EmailPasswordReminder::NOTHING_TO_FILL],
            'KIM approval has no password' => [-1, 'kim_approved', 'Pass: {kim_password}', EmailPasswordReminder::NOTHING_TO_FILL],
            'the wrong token for join'     => [0, 'join', 'Pass: {kim_password}', EmailPasswordReminder::NOTHING_TO_FILL],
            'the wrong token for KIM'      => [-1, 'kim_signup', 'Pass: {fan_password}', EmailPasswordReminder::NOTHING_TO_FILL],
            'Migration 83\'s global copy'  => [0, 'kim_signup', 'Pass: {kim_password}', EmailPasswordReminder::STALE],
            'a collective-only type on a listing' => [$listing, 'kim_signup', 'Pass: {kim_password}', EmailPasswordReminder::STALE],
            'a listing that has gone'      => [999, 'join', 'Pass: {fan_password}', EmailPasswordReminder::STALE],
            'a type Luster has no use for' => [0, 'collective_update_co', 'Pass: {fan_password}', EmailPasswordReminder::STALE],
            'a listing type at collective' => [-1, 'join', 'Pass: {fan_password}', EmailPasswordReminder::STALE],
        ];
    }

    /** @dataProvider savedEmails */
    public function testEachSavedEmailIsDescribedRightly(int $scope, string $type, string $body, string $kind): void
    {
        $this->seed($scope, $type, 'Hi', $body);

        $items = $this->reminder()->items();

        self::assertCount(1, $items);
        self::assertSame($kind, $items[0]['kind']);
    }

    public function testOwnersStillOnLustersOwnEmailsAreLeftAlone(): void
    {
        self::assertSame(0, $this->reminder()->count());
    }

    public function testASavedCopyOfTheOldWordingStaysAsItWas(): void
    {
        $old = "Hi {fan_name},\n  Password: {fan_password}\n\nKeep your password somewhere safe!";
        $this->seed(0, 'join', 'Welcome', $old);

        [, $body] = (new EmailTemplateRepo($this->app->getDatabase()))->resolveForListing(self::LISTING, 'join', ['{fan_name}' => 'Ann', '{fan_password}' => 'pw']);

        self::assertSame("Hi Ann,\n  Password: pw\n\nKeep your password somewhere safe!", $body, 'nobody chose to change it');
        self::assertSame(1, $this->reminder()->count());
    }

    public function testATurnedOffEmailStillCounts(): void
    {
        $this->seed(0, 'join', 'Hi', '{fan_password}', 0);

        self::assertSame(1, $this->reminder()->count());
    }

    public function testAnEmailOverriddenEverywhereStillCounts(): void
    {
        $this->seed(0, 'join', 'Hi', '{fan_password}');
        $this->seed(self::LISTING, 'join', 'Hi', 'No password here');

        self::assertSame(1, $this->reminder()->count());
    }

    public function testATokenInTheSubjectCounts(): void
    {
        $this->seed(0, 'join', '{fan_password}', 'Body');

        self::assertSame(1, $this->reminder()->count());
    }

    public function testTheTokenHasToBeExactlyRight(): void
    {
        $this->seed(0, 'join', 'Hi', '{FAN_PASSWORD} {fan_password_x}');

        self::assertSame(0, $this->reminder()->count(), 'filling tokens is case sensitive, so these never send a password');
    }

    public function testTheUndoHistoryIsNotLookedAt(): void
    {
        $this->pdo->quiet("INSERT INTO lstr_email_template_revisions (fanlisting_id, type, had_row, enabled, subject, body, left_fingerprint) VALUES (0, 'join', 1, 1, 'Hi', '{fan_password}', 'x')");

        self::assertSame(0, $this->reminder()->count());
    }

    public function testBeforeTheTemplatesTableExistsThereIsNoReminderOrCrash(): void
    {
        $this->pdo->quiet('DROP TABLE lstr_email_templates');

        $previousLog = ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_reminder_' . uniqid('', true) . '.log');
        self::assertSame(0, $this->reminder()->count());
        self::assertSame([], $this->reminder()->notes());
        ini_set('error_log', (string) $previousLog);
    }

    // -------------------------------------------------------------------------
    // Approval emails with no password link
    // -------------------------------------------------------------------------

    private function setReset(string $url = 'https://fans.test/reset.php'): void
    {
        $this->pdo->prepare("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('global_form_url_reset', ?)")->execute([$url]);
    }

    /** Registers KIM the way a real install does: under KimAddon's own key ('Kim'). */
    private function installKim(): void
    {
        $this->pdo->prepare('INSERT INTO lstr_addons (addon_key) VALUES (?)')->execute([(new KimAddon())->getKey()]);
    }

    /** @return list<array<string,mixed>> */
    private function notesOfKind(string $kind): array
    {
        return array_values(array_filter($this->reminder()->notes(), static fn(array $n): bool => $n['kind'] === $kind));
    }

    public function testAnApprovalEmailWithNoLinkIsNotedWithAResetPage(): void
    {
        $this->setReset();
        $this->seed(0, 'approve', 'Hi', 'You are in.');

        $notes = $this->notesOfKind('email_has_no_link');

        self::assertCount(1, $notes);
        self::assertTrue($notes[0]['has_page']);
    }

    public function testAnApprovalEmailWithNoLinkAndNoResetPageSaysToSetOne(): void
    {
        $this->seed(0, 'approve', 'Hi', 'You are in.');

        self::assertFalse($this->notesOfKind('email_has_no_link')[0]['has_page']);
    }

    public function testAListingsOwnResetPageCounts(): void
    {
        $this->pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, form_url_reset) VALUES (" . self::LISTING . ", 'https://fans.test/moon/reset.php')");
        $this->seed(self::LISTING, 'approve', 'Hi', 'You are in.');

        self::assertTrue($this->notesOfKind('email_has_no_link')[0]['has_page']);
    }

    public function testNotesDontBringUpTheReminder(): void
    {
        $this->seed(0, 'approve', 'Hi', 'You are in.');

        self::assertNotSame([], $this->reminder()->notes());
        self::assertSame(0, $this->reminder()->count());
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> */
    public static function approvalEmailsNeedingNoNote(): array
    {
        return [
            'has the link' => ['Hi', 'Set it: {reset_url}', 1],
            'turned off'   => ['Hi', 'You are in.', 0],
            'never sent, because its subject is blank' => ['', 'You are in.', 1],
        ];
    }

    /** @dataProvider approvalEmailsNeedingNoNote */
    public function testNoNoteWhereNothingIsWrong(string $subject, string $body, int $enabled): void
    {
        $this->setReset();
        $this->seed(0, 'approve', $subject, $body, $enabled);

        self::assertSame([], $this->reminder()->notes());
    }

    public function testListingsWithNoResetPageAreCounted(): void
    {
        self::assertSame(1, $this->notesOfKind('members_have_no_page')[0]['count']);
    }

    public function testASiteWideResetPageCoversEveryListing(): void
    {
        $this->setReset();

        self::assertSame([], $this->notesOfKind('members_have_no_page'));
    }

    public function testKimNotesOnlyAppearWithKimInstalled(): void
    {
        $this->seed(-1, 'kim_approved', 'Hi', 'You are in.');
        self::assertSame([], $this->notesOfKind('kim_has_no_page'));
        self::assertSame([], $this->notesOfKind('email_has_no_link'));
    }

    public function testAKimSiteWithNoResetPageIsTold(): void
    {
        $this->installKim();
        $this->seed(-1, 'kim_approved', 'Hi', 'You are in.');

        self::assertCount(1, $this->notesOfKind('kim_has_no_page'));
        self::assertFalse($this->notesOfKind('email_has_no_link')[0]['has_page']);
    }

    public function testAKimSiteWithAResetPageIsOnlyToldAboutTheMissingLink(): void
    {
        $this->installKim();
        $this->pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('kim_url_reset', 'https://fans.test/kim-reset.php')");
        $this->seed(-1, 'kim_approved', 'Hi', 'You are in.');

        $links = $this->notesOfKind('email_has_no_link');

        self::assertCount(1, $links);
        self::assertSame(EmailTemplateRepo::TYPE_KIM_APPROVED, $links[0]['type']);
        self::assertTrue($links[0]['has_page']);
        self::assertSame([], $this->notesOfKind('kim_has_no_page'));
    }

    // -------------------------------------------------------------------------
    // The actions
    // -------------------------------------------------------------------------

    /** @param array<string, string> $post */
    private function post(array $post): Request
    {
        return new Request([], $post, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []);
    }

    private function controller(): EmailPasswordController
    {
        return new EmailPasswordController($this->app);
    }

    private function fingerprint(int $scope, string $type): string
    {
        return EmailTemplateChanges::fingerprint((new EmailTemplateChanges($this->app->getDatabase()))->read($scope, $type));
    }

    private function row(int $scope, string $type): array|false
    {
        $stmt = $this->pdo->prepare('SELECT subject, body, enabled FROM lstr_email_templates WHERE fanlisting_id = ? AND type = ?');
        $stmt->execute([$scope, $type]);
        return $stmt->fetch();
    }

    /** @return array<string, string> */
    private function applyPost(int $scope, string $type): array
    {
        return ['listing_id' => (string) $scope, 'type' => $type, 'fingerprint' => $this->fingerprint($scope, $type)];
    }

    public function testConfirmingTheSwitchSavesItAndClearsTheReminder(): void
    {
        $this->seed(0, 'join', 'Welcome', "Hello\n\nPassword: {fan_password}\n\nBye", 0);

        $this->controller()->apply($this->post($this->applyPost(0, 'join')), []);

        self::assertSame(['subject' => 'Welcome', 'body' => "Hello\n\nBye", 'enabled' => 0], $this->row(0, 'join'));
        self::assertArrayHasKey('lstr_flash_success', $_SESSION);
        self::assertSame(0, $this->reminder()->count(), 'it goes away by itself');
    }

    public function testUndoBringsTheEmailAndTheReminderBack(): void
    {
        $before = "Hello\n\nPassword: {fan_password}";
        $this->seed(0, 'join', 'Welcome', $before);
        $this->controller()->apply($this->post($this->applyPost(0, 'join')), []);
        $id = (new EmailTemplateChanges($this->app->getDatabase()))->undoable()[0]['id'];

        $this->controller()->undo($this->post(['revision_id' => (string) $id]), []);

        self::assertSame($before, $this->row(0, 'join')['body']);
        self::assertSame(1, $this->reminder()->count());
    }

    public function testApplyingAnOutOfDatePreviewChangesNothing(): void
    {
        $this->seed(0, 'join', 'Welcome', 'Password: {fan_password}');
        $post = $this->applyPost(0, 'join');
        $this->pdo->quiet("UPDATE lstr_email_templates SET body = 'I rewrote this. Password: {fan_password}'");

        $url = (string) $this->controller()->apply($this->post($post), [])->getRedirectUrl();

        self::assertSame('I rewrote this. Password: {fan_password}', $this->row(0, 'join')['body']);
        self::assertStringContainsString('changed since', (string) $_SESSION['lstr_flash_error']);
        self::assertStringEndsWith('#password-emails', $url);
    }

    /**
     * On a real server the type column ignores capitals (and accents and trailing
     * spaces, which tests/RealDatabase covers), so a row called "Join" is found by
     * the code looking for "join". This makes the test table do the capitals part.
     */
    private function useACapitalsBlindTypeColumn(): void
    {
        $this->pdo->quiet('DROP TABLE lstr_email_templates');
        $this->pdo->quiet("CREATE TABLE lstr_email_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL COLLATE NOCASE,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL, UNIQUE (fanlisting_id, type))");
    }

    public function testARowSpelledDifferentlyIsTheRealEmailNotALeftover(): void
    {
        $this->useACapitalsBlindTypeColumn();
        $this->seed(0, 'Join', 'Hi', 'Password: {fan_password}', 0);

        $items = $this->reminder()->items();

        self::assertCount(1, $items);
        self::assertSame(EmailPasswordReminder::SENDS_PASSWORD, $items[0]['kind']);
        self::assertSame('join', $items[0]['type'], 'the rest of the page knows it by its real name');
    }

    /** @return array<string, array{0: string}> */
    public static function namesPostedForAnEmailSpelledJoin(): array
    {
        return [
            'as stored'         => ['Join'],
            'another spelling'  => ['JOIN'],
            'its real name'     => ['join'],
        ];
    }

    /** @dataProvider namesPostedForAnEmailSpelledJoin */
    public function testAnOffSwitchSpelledDifferentlyCantBeRemovedAsALeftover(string $posted): void
    {
        $this->useACapitalsBlindTypeColumn();
        $this->seed(0, 'Join', 'Hi', 'Password: {fan_password}', 0);

        $this->controller()->removeStale($this->post($this->applyPost(0, $posted)), []);

        self::assertSame(0, $this->row(0, 'join')['enabled'], 'removing it would turn the built-in email back on');
        self::assertStringContainsString("can't be removed", (string) $_SESSION['lstr_flash_error']);
        self::assertSame([], (new EmailTemplateChanges($this->app->getDatabase()))->undoable());
    }

    public function testARealLeftoverCanStillBeRemovedWithTheSameRules(): void
    {
        $this->useACapitalsBlindTypeColumn();
        $this->seed(0, 'collective_update_co', 'Hi', 'Password: {fan_password}');

        $this->controller()->removeStale($this->post($this->applyPost(0, 'collective_update_co')), []);

        self::assertFalse($this->row(0, 'collective_update_co'));
        self::assertArrayHasKey('lstr_flash_success', $_SESSION);
    }

    /** @return array<string, array{0: int, 1: string, 2: string}> */
    public static function rowsThatCantBeSwitched(): array
    {
        return [
            'nothing to fill' => [0, 'approve', 'Pass: {fan_password}'],
            'stale'           => [0, 'kim_signup', 'Pass: {kim_password}'],
            'no token at all' => [0, 'join', 'Hello'],
        ];
    }

    /** @dataProvider rowsThatCantBeSwitched */
    public function testOnlyAnEmailThatSendsAPasswordCanBeSwitched(int $scope, string $type, string $body): void
    {
        $this->seed($scope, $type, 'Hi', $body);

        $this->controller()->apply($this->post($this->applyPost($scope, $type)), []);

        self::assertSame($body, $this->row($scope, $type)['body']);
        self::assertArrayHasKey('lstr_flash_error', $_SESSION);
    }

    public function testRemovingAStaleCopyWorksAndCanBeUndone(): void
    {
        $this->seed(0, 'kim_signup', 'Hi', 'Pass: {kim_password}');

        $this->controller()->removeStale($this->post($this->applyPost(0, 'kim_signup')), []);
        self::assertFalse($this->row(0, 'kim_signup'));
        self::assertSame(0, $this->reminder()->count());

        $id = (new EmailTemplateChanges($this->app->getDatabase()))->undoable()[0]['id'];
        $this->controller()->undo($this->post(['revision_id' => (string) $id]), []);
        self::assertNotFalse($this->row(0, 'kim_signup'));
    }

    /** @return array<string, array{0: int, 1: string, 2: string}> */
    public static function workingEmails(): array
    {
        return [
            'a working join'        => [0, 'join', 'Pass: {fan_password}'],
            'a working approval'    => [0, 'approve', 'Pass: {fan_password}'],
            'a working KIM sign-up' => [-1, 'kim_signup', 'Pass: {kim_password}'],
            'no token at all'       => [0, 'kim_signup', 'Hello'],
        ];
    }

    /** @dataProvider workingEmails */
    public function testRemoveStaleCanNeverDeleteAWorkingEmail(int $scope, string $type, string $body): void
    {
        $this->seed($scope, $type, 'Hi', $body);

        $this->controller()->removeStale($this->post($this->applyPost($scope, $type)), []);

        self::assertNotFalse($this->row($scope, $type));
        self::assertArrayHasKey('lstr_flash_error', $_SESSION);
    }

    public function testAFailedSaveSaysNothingChanged(): void
    {
        $this->seed(0, 'join', 'Welcome', 'Password: {fan_password}');
        $post = $this->applyPost(0, 'join');
        $this->pdo->failOn = '/INSERT INTO lstr_email_template_revisions/';

        $previousLog = ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_reminder_' . uniqid('', true) . '.log');
        $this->controller()->apply($this->post($post), []);
        ini_set('error_log', (string) $previousLog);

        $this->pdo->failOn = null;
        self::assertSame('Password: {fan_password}', $this->row(0, 'join')['body']);
        self::assertStringContainsString('nothing changed', (string) $_SESSION['lstr_flash_error']);
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
    }

    public function testUndoRefusesAnEmailEditedSinceAndSaysWhy(): void
    {
        $this->seed(0, 'join', 'Welcome', 'Password: {fan_password}');
        $this->controller()->apply($this->post($this->applyPost(0, 'join')), []);
        $id = (new EmailTemplateChanges($this->app->getDatabase()))->undoable()[0]['id'];
        $this->pdo->quiet("UPDATE lstr_email_templates SET body = 'Owner edited this'");

        $this->controller()->undo($this->post(['revision_id' => (string) $id]), []);

        self::assertSame('Owner edited this', $this->row(0, 'join')['body']);
        self::assertStringContainsString('edited since', (string) $_SESSION['lstr_flash_error']);
    }

    public function testTheReviewPageTurnsAwayAnEmailThatNoLongerSendsAPassword(): void
    {
        $this->seed(0, 'join', 'Hi', 'No password here');

        $response = $this->controller()->review(new Request(['listing_id' => '0', 'type' => 'join'], [], ['REQUEST_METHOD' => 'GET'], [], []), []);

        self::assertStringEndsWith('#password-emails', (string) $response->getRedirectUrl());
        self::assertArrayHasKey('lstr_flash_error', $_SESSION);
    }

    // -------------------------------------------------------------------------
    // Everywhere it has to be
    // -------------------------------------------------------------------------

    public function testTheMigrationIsInEveryPlaceItHasToBe(): void
    {
        $root    = dirname(__DIR__, 2);
        $migrate = (string) file_get_contents($root . '/public/migrate/index.php');
        $install = (string) file_get_contents($root . '/install/index.php');

        self::assertStringContainsString('// --- Migration 114:', $migrate);
        self::assertStringContainsString(',(114)', $install);

        $columns = static function (string $source): string {
            self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `lstr_email_template_revisions` \((.*?)\) ENGINE=InnoDB/s', $source, $m));
            return (string) preg_replace('/\s+/', ' ', trim($m[1]));
        };
        self::assertSame($columns($install), $columns($migrate), 'a new install and an upgraded one get the same table');
    }

    public function testDeletingAListingCleansUpItsUndoHistory(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/Admin/ListingController.php');

        self::assertStringContainsString('DELETE FROM lstr_email_template_revisions WHERE fanlisting_id = :id', $source);
    }

    public function testEveryLinkMakerUsesTheSameHelper(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['src/Controllers/Public/ResetController.php', 'src/Addons/Kim/Controllers/KimResetController.php', 'src/Addons/Kim/Controllers/KimSignupController.php', 'src/Support/ApprovalEmails.php'] as $file) {
            $source = (string) file_get_contents($root . '/' . $file);
            self::assertStringContainsString('ResetLink::withToken(', $source, $file);
            self::assertStringNotContainsString("'token=' . urlencode(", $source, $file);
        }
    }
}
