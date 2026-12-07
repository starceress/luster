<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Rules\ActiveRules;
use Luster\Addons\Rules\Controllers\RulesAdminController;
use Luster\Addons\Rules\RulesRepo;
use Luster\Addons\Rules\RuleSet;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Support\ListingWordingUpgrade;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Join Rules plan, J3: the Join Rules pages' choices, through the real controller on
 * SQLite. The switch for every listing (modeSave()), a listing's Off / Use the global
 * rules / Custom rules (editSave()), the row's Enable and Disable (toggle()), the bulk
 * actions, and "Fans must agree" on the Global Rules Template (globalSave()). What fans
 * then get is checked through ActiveRules, which the gate and the join form ask.
 *
 * Listings: 3 (custom rules, on), 4 (custom rules, switched off), 5 (a row switched on
 * with no text), 9 and 10 (no row at all).
 */
final class RulesAdminChoicesTest extends TestCase
{
    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_rules_choices_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            "CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '',
                additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL)",
            "INSERT INTO owned (listingid, title, subject) VALUES (3, 'Moon FL', 'The Moon'), (4, 'Stars FL', 'The Stars'), (5, 'Sky FL', 'The Sky'),
                (9, 'Sun FL', 'The Sun'), (10, 'Comet FL', 'The Comet')",
            'CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, listing_type TEXT NULL)',
            "CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)",
            "CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, installed_at TEXT NULL)",
            "INSERT INTO lstr_addons (addon_key) VALUES ('Rules')",
            "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1, gate_type TEXT NOT NULL DEFAULT 'checkbox', gate_label TEXT NOT NULL DEFAULT '',
                use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
                version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)",
            "INSERT INTO lstr_rules (fanlisting_id, body, enabled, gate_type, gate_label) VALUES (3, 'Be kind to the moon.', 1, 'button', 'Onward')",
            "INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (4, 'Be kind to the stars.', 0)",
            "INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (5, '', 1)",
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function controller(): RulesAdminController
    {
        return new RulesAdminController($this->app);
    }

    /** @param array<string, mixed> $body */
    private static function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    private function setting(string $key): string|false|null
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);

        return $stmt->fetchColumn();
    }

    private function set(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)
            ON CONFLICT (setting_key) DO UPDATE SET setting_value = excluded.setting_value')->execute([$key, $value]);
    }

    private function withGlobalText(): void
    {
        $this->set('rules_global_body', 'Be kind to the sun.');
        $this->set('rules_global_version', '2');
    }

    private function row(int $listingId): ?RuleSet
    {
        return (new RulesRepo($this->app->getDatabase()))->getForListing($listingId);
    }

    /** What listing $listingId's fans get: 'own', 'global' or null. */
    private function fansGet(int $listingId): ?string
    {
        $rules = ActiveRules::for($this->app)->forListing($listingId);

        return $rules === null ? null : ($rules->id === 0 ? 'global' : 'own');
    }

    private function flash(string $kind): string
    {
        $message = (string) ($_SESSION['lstr_flash_' . $kind] ?? '');
        unset($_SESSION['lstr_flash_success'], $_SESSION['lstr_flash_error']);

        return $message;
    }

    // -----------------------------------------------------------------------
    // The switch for every listing
    // -----------------------------------------------------------------------

    public function testTheSwitchSavesEachOfItsThreeSettings(): void
    {
        $this->withGlobalText();

        foreach (['every_listing', 'off', 'per_listing'] as $mode) {
            $this->controller()->modeSave(self::post(['rules_mode' => $mode]), []);
            self::assertSame($mode, $this->setting('rules_mode'));
            self::assertStringStartsWith('Saved: ', $this->flash('success'));
        }
        self::assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM lstr_activity_log WHERE action = 'rules.mode_saved'")->fetchColumn());
    }

    public function testEveryListingHasRulesIsRefusedWhileTheGlobalRulesHaveNoText(): void
    {
        $this->set('rules_mode', 'per_listing');
        $this->set('rules_global_body', "  \n ");

        $this->controller()->modeSave(self::post(['rules_mode' => 'every_listing']), []);

        self::assertSame('per_listing', $this->setting('rules_mode'), 'Nothing saved');
        self::assertStringContainsString('Global Rules Template', $this->flash('error'));
    }

    public function testAnUnknownSettingIsRefused(): void
    {
        $this->controller()->modeSave(self::post(['rules_mode' => 'sometimes']), []);

        self::assertFalse($this->setting('rules_mode'));
        self::assertNotSame('', $this->flash('error'));
    }

    /** The switch never touches a listing's own choice, so switching back restores it. */
    public function testSwitchingOffAndBackChangesNoListingsChoice(): void
    {
        $this->withGlobalText();
        $before = $this->pdo->query('SELECT * FROM lstr_rules ORDER BY fanlisting_id')->fetchAll();

        $this->controller()->modeSave(self::post(['rules_mode' => 'off']), []);
        self::assertNull($this->fansGet(3), 'Off: nothing anywhere');
        $this->controller()->modeSave(self::post(['rules_mode' => 'per_listing']), []);

        self::assertSame($before, $this->pdo->query('SELECT * FROM lstr_rules ORDER BY fanlisting_id')->fetchAll());
        self::assertSame('own', $this->fansGet(3), 'Back: its own rules again');
    }

    // -----------------------------------------------------------------------
    // A listing's choice: editSave()
    // -----------------------------------------------------------------------

    /** @param array<string, mixed> $form */
    private function saveListing(int $listingId, array $form): void
    {
        $this->controller()->editSave(self::post($form), ['id' => (string) $listingId]);
    }

    public function testCustomSavesTheTextAgreementAndGate(): void
    {
        $this->saveListing(9, ['rules_choice' => 'custom', 'body' => 'Be kind to the sun.', 'ask_agreement_shown' => '1',
            'gate_type' => 'button', 'gate_label' => 'In']);

        $row = $this->row(9);
        self::assertTrue($row?->enabled);
        self::assertFalse($row?->useGlobal);
        self::assertFalse($row?->askAgreement, 'Unticked, so fans needn\'t agree');
        self::assertSame(['Be kind to the sun.', 'button', 'In'], [$row?->body, $row?->gateType, $row?->gateLabel]);
        self::assertSame('own', $this->fansGet(9));
        self::assertNull(ActiveRules::for($this->app)->toAgreeTo(9), 'Nothing to agree to');
    }

    public function testCustomNeedsText(): void
    {
        $this->saveListing(9, ['rules_choice' => 'custom', 'body' => '  ', 'ask_agreement_shown' => '1', 'ask_agreement' => '1']);

        self::assertNull($this->row(9), 'Nothing saved');
        self::assertStringContainsString('need some rules text', $this->flash('error'));
    }

    public function testUseTheGlobalRulesKeepsTheCustomTextAndGate(): void
    {
        $this->withGlobalText();

        $this->saveListing(3, ['rules_choice' => 'global', 'body' => 'Something the hidden part held.', 'gate_type' => 'checkbox', 'gate_label' => '']);

        $row = $this->row(3);
        self::assertTrue($row?->enabled);
        self::assertTrue($row?->useGlobal);
        self::assertSame(['Be kind to the moon.', 'button', 'Onward', 1], [$row?->body, $row?->gateType, $row?->gateLabel, $row?->version], 'Its custom rules are kept as they were');
        self::assertSame('global', $this->fansGet(3));
    }

    public function testUseTheGlobalRulesNeedsTheirText(): void
    {
        $this->saveListing(3, ['rules_choice' => 'global']);

        self::assertFalse($this->row(3)?->useGlobal, 'Nothing saved');
        self::assertStringContainsString('Global Rules Template has no rules text', $this->flash('error'));
    }

    public function testOffKeepsEverythingAndTheGlobalChoice(): void
    {
        $this->withGlobalText();
        $this->saveListing(3, ['rules_choice' => 'global']);

        $this->saveListing(3, ['rules_choice' => 'off', 'body' => 'Something else.']);

        $row = $this->row(3);
        self::assertFalse($row?->enabled);
        self::assertTrue($row?->useGlobal, 'Off keeps the Global choice, for the row\'s Enable');
        self::assertSame('Be kind to the moon.', $row?->body, 'and the custom text');
        self::assertNull($this->fansGet(3));
    }

    /**
     * A form with no rules_choice (Edit Listing's Forms tab, from J4 on) keeps the choice
     * as saved, on or off and Global or Custom, and saves only the Custom part.
     */
    public function testAFormWithoutTheChoiceKeepsIt(): void
    {
        $this->withGlobalText();
        $this->saveListing(3, ['rules_choice' => 'global']);

        $this->saveListing(3, ['body' => 'Be very kind to the moon.', 'ask_agreement_shown' => '1', 'ask_agreement' => '1', 'gate_type' => 'checkbox', 'gate_label' => '']);

        $row = $this->row(3);
        self::assertTrue($row?->enabled, 'Still on');
        self::assertTrue($row?->useGlobal, 'Still Global');
        self::assertSame('Be very kind to the moon.', $row?->body, 'The custom text saved for later');

        $this->saveListing(4, ['body' => 'Be kind to the stars, really.']);
        self::assertFalse($this->row(4)?->enabled, 'A switched-off listing stays off');
    }

    public function testBeforeMigration119TheGlobalChoiceIsRefused(): void
    {
        $this->withGlobalText();
        $this->pdo->quiet('ALTER TABLE lstr_rules RENAME TO lstr_rules_new');
        $this->pdo->quiet("CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, gate_type TEXT NOT NULL DEFAULT 'checkbox', gate_label TEXT NOT NULL DEFAULT '',
            version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)");
        $this->pdo->quiet("INSERT INTO lstr_rules (fanlisting_id, body) VALUES (3, 'Be kind to the moon.')");

        $this->saveListing(3, ['rules_choice' => 'global']);

        self::assertStringContainsString('migration step', $this->flash('error'));
        self::assertSame('own', $this->fansGet(3), 'Still its own rules');
    }

    // -----------------------------------------------------------------------
    // The row's Enable / Disable: toggle()
    // -----------------------------------------------------------------------

    public function testDisableThenEnablePutsBackAGlobalListing(): void
    {
        $this->withGlobalText();
        $this->saveListing(3, ['rules_choice' => 'global']);
        $before = $this->row(3);

        $this->controller()->toggle(self::post([]), ['id' => '3']);
        self::assertFalse($this->row(3)?->enabled, 'Disabled');
        $this->controller()->toggle(self::post([]), ['id' => '3']);

        $after = $this->row(3);
        self::assertTrue($after?->enabled, 'Enabled again');
        self::assertTrue($after?->useGlobal, 'Still Global');
        self::assertSame([$before?->body, $before?->gateType, $before?->gateLabel, $before?->askAgreement, $before?->version],
            [$after?->body, $after?->gateType, $after?->gateLabel, $after?->askAgreement, $after?->version], 'and its custom settings kept');
        self::assertSame('global', $this->fansGet(3));
    }

    public function testEnablingAGlobalListingNeedsTheGlobalTextNotItsOwn(): void
    {
        $this->pdo->quiet("INSERT INTO lstr_rules (fanlisting_id, body, enabled, use_global) VALUES (9, '', 0, 1)");

        $this->controller()->toggle(self::post([]), ['id' => '9']);
        self::assertFalse($this->row(9)?->enabled, 'No global text: refused');
        self::assertStringContainsString('uses the global rules', $this->flash('error'));

        $this->withGlobalText();
        $this->controller()->toggle(self::post([]), ['id' => '9']);
        self::assertTrue($this->row(9)?->enabled, 'With global text: on, though it has no text of its own');
    }

    // -----------------------------------------------------------------------
    // Bulk actions
    // -----------------------------------------------------------------------

    /** @param list<int> $ids */
    private function bulk(string $action, array $ids): void
    {
        $this->controller()->bulk(self::post(['bulk_action' => $action, 'ids' => array_map('strval', $ids)]), []);
    }

    public function testBulkUseGlobalRulesWorksWithAndWithoutARow(): void
    {
        $this->withGlobalText();

        $this->bulk('use_global', [4, 9]);

        $stars = $this->row(4);
        self::assertTrue($stars?->enabled && $stars->useGlobal, 'Listing 4\'s row: on, Global');
        self::assertSame('Be kind to the stars.', $stars?->body, 'its own text kept');
        $sun = $this->row(9);
        self::assertTrue($sun?->enabled && $sun->useGlobal, 'Listing 9 had no row: it gets one, on, Global');
        self::assertSame(['', true], [$sun?->body, $sun?->askAgreement]);
        self::assertSame(['global', 'global'], [$this->fansGet(4), $this->fansGet(9)]);
        self::assertSame('2 listings now use the global rules.', $this->flash('success'));
    }

    public function testBulkUseGlobalRulesNeedsTheirText(): void
    {
        $this->bulk('use_global', [9]);

        self::assertNull($this->row(9));
        self::assertStringContainsString('no rules text yet', $this->flash('error'));
    }

    /** Enable switches on only what would show something, and says how many it skipped. */
    public function testBulkEnableSkipsRowsWithNothingToShow(): void
    {
        $this->pdo->quiet("INSERT INTO lstr_rules (fanlisting_id, body, enabled, use_global) VALUES (9, '', 0, 1)");
        $this->pdo->quiet("UPDATE lstr_rules SET enabled = 0 WHERE fanlisting_id = 5");

        $this->bulk('enable', [4, 5, 9, 10]);

        self::assertTrue($this->row(4)?->enabled, 'Custom with text: on');
        self::assertFalse($this->row(5)?->enabled, 'Custom without text: skipped');
        self::assertFalse($this->row(9)?->enabled, 'Global while the global rules have no text: skipped');
        self::assertNull($this->row(10), 'No rules at all: skipped, and no row made');
        self::assertStringStartsWith('1 rule set enabled. 3 skipped', $this->flash('success'));

        $this->bulk('enable', [10]);
        self::assertStringStartsWith('0 rule sets enabled. 1 skipped: it has no rules text to show', $this->flash('success'), 'Even alone, it\'s reported');

        $this->withGlobalText();
        $this->bulk('enable', [9]);
        self::assertTrue($this->row(9)?->enabled, 'Global, once they have text: on');
    }

    // -----------------------------------------------------------------------
    // The Global Rules Template: globalSave()
    // -----------------------------------------------------------------------

    /** @param array<string, string> $extra */
    private function saveGlobal(array $extra = []): void
    {
        $this->controller()->globalSave(self::post(['body' => 'Be kind to the sun.', 'gate_type' => 'checkbox', 'gate_label' => ''] + $extra), []);
    }

    public function testFansMustAgreeIsSavedForTheGlobalRules(): void
    {
        $this->set('rules_mode', 'every_listing');

        $this->saveGlobal(['ask_agreement' => '1']);
        self::assertSame('1', $this->setting('rules_global_ask_agreement'));
        self::assertNotNull(ActiveRules::for($this->app)->toAgreeTo(9), 'Listing 9 (no row) gets the global gate');

        $this->saveGlobal();
        self::assertSame('0', $this->setting('rules_global_ask_agreement'));
        self::assertSame('global', $this->fansGet(9), 'It still has the global rules');
        self::assertNull(ActiveRules::for($this->app)->toAgreeTo(9), 'but nobody is asked to agree');
        self::assertSame('every_listing', $this->setting('rules_mode'), 'and this page never changes the switch');
        self::assertFalse($this->setting('rules_global_gate_enabled'));
    }

    public function testEmptyingTheGlobalRulesSaysWhoNowShowsNone(): void
    {
        $this->set('rules_mode', 'every_listing');
        $this->saveGlobal(['ask_agreement' => '1']);
        $this->flash('success');

        $this->controller()->globalSave(self::post(['body' => '', 'ask_agreement' => '1']), []);

        // Listings 4 (off), 5 (custom, no text), 9 and 10 (no row) use the global rules.
        self::assertStringContainsString('the 4 listings set to use it show no rules until it does', $this->flash('success'));
    }

    public function testAnUntouchedSaveWithOtherLineEndingsKeepsTheGlobalRulesVersion(): void
    {
        // Stored with LF (an import or a template pack); the browser posts the same text with CRLF.
        $this->set('rules_global_body', "Be kind to the sun.\nNo direct links.");
        $this->set('rules_global_version', '3');

        $this->controller()->globalSave(self::post(['body' => "Be kind to the sun.\r\nNo direct links.", 'gate_type' => 'checkbox', 'gate_label' => '']), []);

        self::assertSame('3', $this->setting('rules_global_version'));
        self::assertStringNotContainsString('agreements', $this->flash('success'), 'Nobody is told their agreements were reset');
    }

    /**
     * Listing wording plan, L2: the starter rules saved as they were (CRLF from the browser,
     * or LF from an import), Migration 124's new words, then both pages saved again without
     * editing. Neither version moves, so nobody has to agree again.
     *
     * @dataProvider lineEndings
     */
    public function testAnUntouchedSaveAfterMigration124KeepsBothRulesVersions(string $eol): void
    {
        $this->pdo->quiet('ALTER TABLE lstr_fanlisting_settings ADD COLUMN success_template TEXT NULL');
        $this->pdo->quiet('ALTER TABLE lstr_fanlisting_settings ADD COLUMN updated_at TEXT NULL');
        $old =str_replace("\n", $eol, ListingWordingUpgrade::oldTexts('rules_body')[0]);
        $this->set('rules_global_body', $old);
        $this->set('rules_global_version', '3');
        $this->pdo->prepare('UPDATE lstr_rules SET body = ?, version = 5 WHERE fanlisting_id = 3')->execute([$old]);

        self::assertSame(2, ListingWordingUpgrade::run($this->pdo, static fn(string $table): bool => true));
        $new = (string) $this->setting('rules_global_body');
        self::assertSame(str_replace("\n", $eol, strtr(ListingWordingUpgrade::oldTexts('rules_body')[0], ListingWordingUpgrade::SWAPS)), $new);
        self::assertSame($new, $this->row(3)?->body);

        // The browser always posts CRLF.
        $posted = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $new));
        $this->controller()->globalSave(self::post(['body' => $posted, 'gate_type' => 'checkbox', 'gate_label' => '']), []);
        self::assertSame('3', $this->setting('rules_global_version'));
        self::assertStringNotContainsString('agreements', $this->flash('success'));

        $this->saveListing(3, ['rules_choice' => 'custom', 'body' => $posted, 'ask_agreement_shown' => '1', 'ask_agreement' => '1',
            'gate_type' => 'button', 'gate_label' => 'Onward']);
        self::assertSame(5, $this->row(3)?->version);
    }

    /** @return array<string, array{0: string}> */
    public static function lineEndings(): array
    {
        return ['saved from the browser (CRLF)' => ["\r\n"], 'imported (LF)' => ["\n"]];
    }

    public function testAChangedGlobalRulesTextStillBumpsTheVersion(): void
    {
        $this->set('rules_global_body', "Be kind to the sun.\nNo direct links.");
        $this->set('rules_global_version', '3');

        $this->controller()->globalSave(self::post(['body' => "Be kind to the sun.\r\nNo hotlinking.", 'gate_type' => 'checkbox', 'gate_label' => '']), []);

        self::assertSame('4', $this->setting('rules_global_version'));
        self::assertStringContainsString('All existing agreements', $this->flash('success'));
    }

    // -----------------------------------------------------------------------
    // Join Rules Settings: Save, Reset to Default, and Clear (admin design audit AD-08)
    // -----------------------------------------------------------------------

    public function testSettingsSaveKeepsTheNumberWithinItsLimits(): void
    {
        $this->controller()->settingsSave(self::post(['settings_action' => '', 'rules_per_page' => '25']), []);
        self::assertSame('25', $this->setting('rules_index_per_page'));
        self::assertSame('Settings saved.', $this->flash('success'));

        $this->controller()->settingsSave(self::post(['settings_action' => '', 'rules_per_page' => '500']), []);
        self::assertSame('100', $this->setting('rules_index_per_page'));
    }

    public function testResetToDefaultSavesTen(): void
    {
        $this->set('rules_index_per_page', '25');

        $this->controller()->settingsSave(self::post(['settings_action' => 'reset', 'rules_per_page' => '40']), []);

        self::assertSame('10', $this->setting('rules_index_per_page'));
        self::assertStringContainsString('reset to default', $this->flash('success'));
    }

    /**
     * Clear used to save an empty setting straight away, while Clear on KIM Settings only
     * undoes unsaved typing. Now it's a reset button like KIM's: nothing is sent. A page
     * opened before the update can still send "clear"; that saves what its form shows.
     */
    public function testClearNoLongerSavesAnything(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/addons/rules/settings.php');
        self::assertStringContainsString('<button type="reset" class="btn btn-ghost">Clear</button>', $page);
        self::assertStringNotContainsString('data-set-value="clear"', $page);

        $this->set('rules_index_per_page', '25');
        $this->controller()->settingsSave(self::post(['settings_action' => 'clear', 'rules_per_page' => '30']), []);

        self::assertSame('30', $this->setting('rules_index_per_page'), 'saved as shown, not blanked');
        self::assertSame('Settings saved.', $this->flash('success'));
    }

    /**
     * Review round 1: an empty value the old Clear saved means "the default" on both pages.
     * The Settings page used to show 5 for it (0, clamped), so saving it unchanged stored 5.
     */
    public function testAnEmptySavedValueShowsAndSavesTheDefaultTen(): void
    {
        $this->set('rules_index_per_page', '');
        // The admin layout includes its parts through LUSTER_BASE.
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

        $response = $this->controller()->settingsForm(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1']), []);
        self::assertSame(200, $response->getStatus());
        self::assertMatchesRegularExpression('/name="rules_per_page"[^>]*value="10"|value="10"[^>]*name="rules_per_page"/s', $response->getBody());

        // Saving the page as shown keeps the default.
        $this->controller()->settingsSave(self::post(['settings_action' => '', 'rules_per_page' => '10']), []);
        self::assertSame('10', $this->setting('rules_index_per_page'));
    }
}
