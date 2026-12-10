<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Rules\Controllers\RulesAdminController;
use Luster\Controllers\Admin\ListingController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Edit Listing keeps several forms in one tab (Forms: Additional Fields, Join Rules
 * and Security Questions; Website Setup: Code Snippets and Form URLs). A save comes
 * back to its own section: the address names the section (?tab=embed, ?tab=rules),
 * and admin.js opens the tab holding it. These are the saves that used to land on
 * General. Form URLs and Advanced share one route, so each also keeps the other's
 * values.
 */
final class EditListingSaveLandingTest extends TestCase
{
    private const LISTING = 3;

    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_save_landing_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $this->pdo->upsertKey = 'fanlisting_id';
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            "CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '',
                additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL)",
            "INSERT INTO owned (listingid, title, url, subject, dbtable) VALUES (3, 'Moon FL', 'https://fans.test/moon/', 'The Moon', 'fl_moon')",
            "CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY,
                form_url_join TEXT NOT NULL DEFAULT '', form_url_update TEXT NOT NULL DEFAULT '', form_url_reset TEXT NOT NULL DEFAULT '',
                form_url_codes_submit TEXT NOT NULL DEFAULT '', codes_submit_enabled INTEGER NOT NULL DEFAULT 1,
                db_host TEXT NOT NULL DEFAULT '', db_name TEXT NOT NULL DEFAULT '', db_user TEXT NOT NULL DEFAULT '', db_pass TEXT NOT NULL DEFAULT '',
                country_field_enabled INTEGER NULL, contact_enabled INTEGER NOT NULL DEFAULT 1, contact_recipient TEXT NULL,
                form_url_contact TEXT NOT NULL DEFAULT '', affiliate_apply_enabled INTEGER NOT NULL DEFAULT 1,
                form_url_affiliate_apply TEXT NOT NULL DEFAULT '', redirect_url_affiliate_apply TEXT NOT NULL DEFAULT '')",
            "INSERT INTO lstr_fanlisting_settings (fanlisting_id, form_url_join, db_host) VALUES (3, 'fans/join.php', 'db.fans.test')",
            "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 0, gate_type TEXT NOT NULL DEFAULT 'checkbox', gate_label TEXT NOT NULL DEFAULT '',
                version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)",
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
            "CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)",
            "INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('template_check_revision', '0')",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
    }

    /** @param array<string,mixed> $body */
    private static function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    /** @return array<string,mixed> */
    private function settings(): array
    {
        return $this->pdo->query('SELECT * FROM lstr_fanlisting_settings WHERE fanlisting_id = 3')->fetch();
    }

    // ------------------------------------------------------------------
    // Form URLs (Website Setup) and Separate Database Login (Advanced)
    // ------------------------------------------------------------------

    public function testFormUrlsComesBackToItsSectionAndKeepsTheDatabaseLogin(): void
    {
        $response = (new ListingController($this->app))->saveEmbed(self::post([
            'return_tab'       => 'embed',
            'form_url_join'    => 'moon/join.php',
            'form_url_contact' => 'moon/contact.php',
        ]), ['id' => (string) self::LISTING]);

        self::assertSame('https://luster.test/admin/listings/3/edit?tab=embed', $response->getRedirectUrl());
        $saved = $this->settings();
        self::assertSame('moon/join.php', $saved['form_url_join']);
        self::assertSame('moon/contact.php', $saved['form_url_contact']);
        self::assertSame('db.fans.test', $saved['db_host'], "Advanced's value, which this form doesn't send, is kept");
    }

    public function testTheDatabaseLoginComesBackToAdvancedAndKeepsTheFormUrls(): void
    {
        $response = (new ListingController($this->app))->saveEmbed(self::post([
            'return_tab' => 'advanced',
            'db_host'    => 'localhost',
            'db_name'    => 'moon_db',
            'db_user'    => 'moon',
            'db_pass'    => '',
        ]), ['id' => (string) self::LISTING]);

        self::assertSame('https://luster.test/admin/listings/3/edit?tab=advanced', $response->getRedirectUrl());
        $saved = $this->settings();
        self::assertSame('localhost', $saved['db_host']);
        self::assertSame('moon_db', $saved['db_name']);
        self::assertSame('fans/join.php', $saved['form_url_join'], "Form URLs' value, which this form doesn't send, is kept");
    }

    /** @return array<string, array{array<string,string>}> */
    public static function noUsableReturnTab(): array
    {
        return [
            'none sent (an older page)' => [[]],
            'a name it does not know'   => [['return_tab' => 'general']],
            'something odd'             => [['return_tab' => 'embed?x=1']],
        ];
    }

    /** @param array<string,string> $extra */
    #[DataProvider('noUsableReturnTab')]
    public function testWithoutAKnownReturnTabTheSaveLandsOnGeneralAsBefore(array $extra): void
    {
        $response = (new ListingController($this->app))->saveEmbed(
            self::post(['form_url_join' => 'moon/join.php'] + $extra),
            ['id' => (string) self::LISTING],
        );

        self::assertSame('https://luster.test/admin/listings/3/edit', $response->getRedirectUrl());
        self::assertSame('moon/join.php', $this->settings()['form_url_join'], 'still saved');
    }

    // ------------------------------------------------------------------
    // Join Rules (Forms)
    // ------------------------------------------------------------------

    public function testRulesSavedFromTheListingComeBackToTheRulesSection(): void
    {
        $response = (new RulesAdminController($this->app))->editSave(self::post([
            'body'                 => '<p>Be kind to the moon.</p>',
            'rules_choice'         => 'custom',
            'ask_agreement_shown'  => '1',
            'ask_agreement'        => '1',
            '_redirect_to_listing' => (string) self::LISTING,
        ]), ['id' => (string) self::LISTING]);

        self::assertSame('https://luster.test/admin/listings/3/edit?tab=rules', $response->getRedirectUrl());
        self::assertSame('<p>Be kind to the moon.</p>', $this->pdo->query('SELECT body FROM lstr_rules WHERE fanlisting_id = 3')->fetchColumn());
    }

    public function testARefusedRulesSaveFromTheListingAlsoComesBackToTheRulesSection(): void
    {
        $response = (new RulesAdminController($this->app))->editSave(self::post([
            'body'                 => '',
            'rules_choice'         => 'custom',
            'ask_agreement_shown'  => '1',
            'ask_agreement'        => '1',
            '_redirect_to_listing' => (string) self::LISTING,
        ]), ['id' => (string) self::LISTING]);

        self::assertSame('https://luster.test/admin/listings/3/edit?tab=rules', $response->getRedirectUrl());
        self::assertFalse($this->pdo->query('SELECT body FROM lstr_rules WHERE fanlisting_id = 3')->fetchColumn(), 'nothing saved');
        self::assertNotSame('', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    public function testRulesSavedFromTheRulesPageStayOnTheRulesPage(): void
    {
        $response = (new RulesAdminController($this->app))->editSave(self::post([
            'body'    => '<p>Be kind to the moon.</p>',
            'rules_choice' => 'custom',
        ]), ['id' => (string) self::LISTING]);

        self::assertSame('https://luster.test/admin/rules/3/edit', $response->getRedirectUrl());
    }
}
