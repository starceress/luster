<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\EmailTemplatesController;
use Luster\Core\Application;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\TruncatedEmailTemplateTypes;
use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use Luster\Tests\Unit\Support\SqliteDatabase;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The small email bugs: a template name too long for its column, half-sent forms
 * wiping templates, imported email text going unused, and the collective adoption
 * form on the enth_ layout.
 */
final class EmailTemplateSmallBugsTest extends TestCase
{
    use EnthusiastImportFixture;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];
    }

    protected function tearDown(): void
    {
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    // -------------------------------------------------------------------------
    // The type column
    // -------------------------------------------------------------------------

    public function testEveryTemplateNameFitsTheColumn(): void
    {
        $installer = (string) file_get_contents(dirname(__DIR__, 2) . '/install/index.php');
        self::assertSame(1, preg_match('/`lstr_email_templates`.*?`type`\s+VARCHAR\((\d+)\)/s', $installer, $m));

        foreach (EmailTemplateRepo::TYPES as $type) {
            self::assertLessThanOrEqual((int) $m[1], strlen($type), $type);
        }
    }

    private function templatesDb(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec("CREATE TABLE lstr_email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL,
            UNIQUE (fanlisting_id, type))");
        $pdo->exec("CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)");
        $pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('template_check_revision', '0')");
        return $pdo;
    }

    private function insertTemplate(PDO $pdo, int $scope, string $type, string $subject, string $body, int $enabled = 1): void
    {
        $pdo->prepare('INSERT INTO lstr_email_templates (fanlisting_id, type, subject, body, enabled) VALUES (?, ?, ?, ?, ?)')
            ->execute([$scope, $type, $subject, $body, $enabled]);
    }

    /** @return list<array<string,mixed>> */
    private function templates(PDO $pdo): array
    {
        return $pdo->query('SELECT fanlisting_id, type, subject, body, enabled FROM lstr_email_templates ORDER BY fanlisting_id, type')->fetchAll();
    }

    public function testACutOffRowGetsItsRealNameAndKeepsWhatWasSaved(): void
    {
        $pdo = $this->templatesDb();
        $this->insertTemplate($pdo, -1, TruncatedEmailTemplateTypes::TRUNCATED, 'Saved', 'Saved text', 0);

        self::assertSame(['renamed' => 1, 'left' => 0], TruncatedEmailTemplateTypes::repair($pdo));
        self::assertSame([[
            'fanlisting_id' => -1, 'type' => EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM, 'subject' => 'Saved', 'body' => 'Saved text', 'enabled' => 0,
        ]], $this->templates($pdo));
    }

    public function testACutOffRowIsLeftAloneWhenTheRealOneIsThere(): void
    {
        $pdo = $this->templatesDb();
        $this->insertTemplate($pdo, -1, TruncatedEmailTemplateTypes::TRUNCATED, 'Old', 'Old text');
        $this->insertTemplate($pdo, -1, EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM, 'Real', 'Real text');
        $before = $this->templates($pdo);

        self::assertSame(['renamed' => 0, 'left' => 1], TruncatedEmailTemplateTypes::repair($pdo));
        self::assertSame($before, $this->templates($pdo));
    }

    public function testRunningTheRepairAgainChangesNothing(): void
    {
        $pdo = $this->templatesDb();
        $this->insertTemplate($pdo, -1, TruncatedEmailTemplateTypes::TRUNCATED, 'Saved', 'Saved text');
        TruncatedEmailTemplateTypes::repair($pdo);
        $after = $this->templates($pdo);

        self::assertSame(['renamed' => 0, 'left' => 0], TruncatedEmailTemplateTypes::repair($pdo));
        self::assertSame($after, $this->templates($pdo));
    }

    public function testTheMigrationIsInEveryPlaceItHasToBe(): void
    {
        $root = dirname(__DIR__, 2);
        $migrate = (string) file_get_contents($root . '/public/migrate/index.php');

        self::assertStringContainsString('// --- Migration 113:', $migrate);
        self::assertStringContainsString('MODIFY `type` VARCHAR(40) NOT NULL', $migrate);
        self::assertLessThan(
            strpos($migrate, 'TruncatedEmailTemplateTypes::repair($pdo)'),
            strpos($migrate, 'MODIFY `type` VARCHAR(40) NOT NULL'),
            'wider first, or the real name would be cut off again',
        );
    }

    // -------------------------------------------------------------------------
    // A form that only partly arrived
    // -------------------------------------------------------------------------

    /** @return array{0: Application, 1: TracingPdo} */
    private function saveFixture(): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_email_save_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $pdo = TracingPdo::memory();
        $pdo->upsertKey = 'fanlisting_id, type';
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($app->getDatabase(), $pdo);

        $pdo->quiet("CREATE TABLE lstr_email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL,
            UNIQUE (fanlisting_id, type))");
        $pdo->quiet("CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NOT NULL DEFAULT '', created_at TEXT NULL)");
        $pdo->quiet("CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)");
        $pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('template_check_revision', '0')");
        $pdo->statements = [];

        return [$app, $pdo];
    }

    /** @return array<string, string> Every global template's fields, as the form sends them. */
    private function wholeForm(): array
    {
        $post = [];
        foreach (EmailTemplateRepo::LISTING_TYPES as $type) {
            $post['email_subject_' . $type] = 'Subject ' . $type;
            $post['email_body_' . $type]    = 'Body ' . $type;
            $post['email_enabled_' . $type] = '1';
        }
        return $post;
    }

    private function save(Application $app, array $post): string
    {
        $request = new Request([], ['scope' => 'global'] + $post, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []);
        return (string) (new EmailTemplatesController($app))->save($request, [])->getRedirectUrl();
    }

    public function testAWholeFormSavesEveryTemplate(): void
    {
        [$app, $pdo] = $this->saveFixture();

        $this->save($app, $this->wholeForm());

        self::assertSame(count(EmailTemplateRepo::LISTING_TYPES), (int) $pdo->query('SELECT COUNT(*) FROM lstr_email_templates')->fetchColumn());
        self::assertSame('Email templates saved.', $_SESSION['lstr_flash_success'] ?? null);
    }

    public function testATemplateMissingFromThePostIsLeftAlone(): void
    {
        [$app, $pdo] = $this->saveFixture();
        $pdo->quiet("INSERT INTO lstr_email_templates (fanlisting_id, type, subject, body, enabled) VALUES (0, 'approve', 'Mine', 'My text', 1)");
        $post = $this->wholeForm();
        unset($post['email_subject_approve'], $post['email_body_approve'], $post['email_enabled_approve']);

        $this->save($app, $post);

        $row = $pdo->query("SELECT subject, body, enabled FROM lstr_email_templates WHERE fanlisting_id = 0 AND type = 'approve'")->fetch();
        self::assertSame(['subject' => 'Mine', 'body' => 'My text', 'enabled' => 1], $row);
        self::assertSame('Email templates saved.', $_SESSION['lstr_flash_success'] ?? null);
    }

    /** @return array<string, array{0: string}> */
    public static function halfAPair(): array
    {
        return ['the body is missing' => ['email_body_join'], 'the subject is missing' => ['email_subject_join']];
    }

    /** @dataProvider halfAPair */
    public function testHalfATemplateStopsTheWholeSave(string $missing): void
    {
        [$app, $pdo] = $this->saveFixture();
        $post = $this->wholeForm();
        unset($post[$missing]);

        $url = $this->save($app, $post);

        self::assertSame([], $pdo->statementsMatching('/lstr_email_templates|lstr_activity_log/'), 'not one type written, even the ones before it');
        self::assertSame("Part of the form didn't arrive, so nothing was saved. Please reload the page and try again.", $_SESSION['lstr_flash_error'] ?? null);
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertStringEndsWith('/admin/emails?tab=templates', $url);
    }

    public function testAnEmptyPostSavesNothing(): void
    {
        [$app, $pdo] = $this->saveFixture();

        $this->save($app, []);

        self::assertSame([], $pdo->statementsMatching('/lstr_email_templates|lstr_activity_log/'));
        self::assertArrayHasKey('lstr_flash_error', $_SESSION);
    }

    public function testClearingASubjectIsStillAllowed(): void
    {
        [$app, $pdo] = $this->saveFixture();
        $post = $this->wholeForm();
        $post['email_subject_join'] = '';

        $this->save($app, $post);

        self::assertSame('', $pdo->query("SELECT subject FROM lstr_email_templates WHERE type = 'join'")->fetchColumn());
    }

    // -------------------------------------------------------------------------
    // Imported email text
    // -------------------------------------------------------------------------

    private function importedRow(PDO $tgt): array
    {
        return (array) $tgt->query("SELECT subject, body FROM lstr_email_templates WHERE type = 'join'")->fetch();
    }

    public function testANewImportedTemplateGetsASubjectSoItIsReallyUsed(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 4, 'moon', 'https://fans.test/moon/', ['emailsignup' => 'Hello $$fan_name$$']);

        $this->runImport($src, $tgt, ['import_owned_listings' => '1', 'import_templates' => '1']);

        $row = $this->importedRow($tgt);
        self::assertSame(EmailTemplateRepo::defaultSubject(EmailTemplateRepo::TYPE_JOIN), $row['subject']);
        [$sent, $sentBody] = EmailTemplateRepo::resolve((object) ['enabled' => true, 'subject' => $row['subject'], 'body' => $row['body']], EmailTemplateRepo::TYPE_JOIN, ['{fan_name}' => 'Ann']);
        self::assertNotSame('', $sent);
        self::assertSame('Hello Ann', $sentBody, 'the imported text goes out, not the built-in');
    }

    public function testARowThatAlreadyHasABlankSubjectStaysThatWayOnAReimport(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 4, 'moon', 'https://fans.test/moon/', ['emailsignup' => 'New text']);
        $this->addTargetListing($tgt, 7, 'moon', 'https://fans.test/moon/');
        $tgt->exec("INSERT INTO lstr_email_templates (fanlisting_id, type, enabled, subject, body) VALUES (7, 'join', 1, '', 'Old text')");

        $this->runImport($src, $tgt, ['import_templates' => '1', 'conflict_strategy' => 'overwrite']);

        self::assertSame(['subject' => '', 'body' => 'New text'], $this->importedRow($tgt));
    }

    // -------------------------------------------------------------------------
    // The adoption form on the enth_ layout
    // -------------------------------------------------------------------------

    public function testTheAdoptableListIsReadOnTheEnthLayout(): void
    {
        $db = SqliteDatabase::make("CREATE TABLE enth_fanlistings (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '',
                additional_info TEXT NOT NULL DEFAULT '', category INTEGER NOT NULL DEFAULT 0,
                upcoming INTEGER NOT NULL DEFAULT 0, trouble INTEGER NOT NULL DEFAULT 0, opened TEXT NULL);
            CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, for_adoption INTEGER NOT NULL DEFAULT 0)");
        $pdo = $db->pdo();
        $pdo->exec("INSERT INTO enth_fanlistings (id, name, subject, upcoming, trouble) VALUES
            (1, 'bravo', 'B', 0, 0), (2, 'Alpha', 'A', 1, 0), (3, 'Closed', 'C', 0, 1), (4, 'Not Offered', 'D', 0, 0)");
        $pdo->exec('INSERT INTO lstr_fanlisting_settings (fanlisting_id, for_adoption) VALUES (1, 1), (2, 1), (3, 1), (4, 0)');

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_adopt_' . uniqid('', true) . '.php';
        file_put_contents($path, "<?php return ['enth_table_prefix' => 'enth_'];");
        $config = new Config($path);
        unlink($path);

        self::assertSame(
            [['id' => 2, 'title' => 'Alpha'], ['id' => 1, 'title' => 'bravo']],
            (new ListingSettingsRepo($db))->getAdoptableListings(new ListingRepo($db, $config)),
        );
    }
}
