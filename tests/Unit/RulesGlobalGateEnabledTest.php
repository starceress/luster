<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Rules\ActiveRules;
use Luster\Addons\Rules\Controllers\RulesAdminController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Join Rules plan, J2: the Global Rules Template's Gate Enabled checkbox keeps doing
 * what it did until the Join Rules page gets its own switch (J3). It now saves the
 * every-listing switch, rules_mode: ticked is "Every listing has rules" (the global
 * rules on every listing without rules of its own), unticked "Choose per listing".
 * Nothing reads the old rules_global_gate_enabled once rules_mode is saved.
 */
final class RulesGlobalGateEnabledTest extends TestCase
{
    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_rules_gate_enabled_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            "CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)",
            "CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, installed_at TEXT NULL)",
            "INSERT INTO lstr_addons (addon_key) VALUES ('Rules')",
            "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1, gate_type TEXT NOT NULL DEFAULT 'checkbox', gate_label TEXT NOT NULL DEFAULT '',
                use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
                version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)",
            // Listing 3's own rules are switched off; listing 4 has its own, switched on.
            "INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (3, 'Be kind to the moon.', 0)",
            "INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (4, 'Be kind to the stars.', 1)",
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

    /** The Global Rules Template form, sent with Gate Enabled ticked or not. */
    private function saveGlobal(bool $gateEnabled): void
    {
        $body = ['body' => 'Be kind to the sun.', 'gate_type' => 'checkbox', 'gate_label' => ''];
        if ($gateEnabled) {
            $body['gate_enabled'] = '1';
        }
        (new RulesAdminController($this->app))->globalSave(new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']), []);
    }

    private function setting(string $key): string|false|null
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);

        return $stmt->fetchColumn();
    }

    /** What the rules gate on a listing asks a fan to agree to (it asks ActiveRules). */
    private function gateOn(int $listingId): ?string
    {
        return ActiveRules::for($this->app)->toAgreeTo($listingId)?->fingerprint();
    }

    public function testTickingGateEnabledPutsTheGlobalRulesOnEveryListingWithoutItsOwn(): void
    {
        $this->saveGlobal(true);

        self::assertSame(ActiveRules::MODE_EVERY_LISTING, $this->setting('rules_mode'));
        self::assertFalse($this->setting('rules_global_gate_enabled'), 'The old setting isn\'t written');
        self::assertSame('0:2', $this->gateOn(3), 'Listing 3 (own rules off) gets the global gate');
        self::assertSame('0:2', $this->gateOn(9), 'and so does a listing with no row');
        self::assertSame('2:1', $this->gateOn(4), 'Listing 4 keeps its own rules');
    }

    public function testUntickingItStopsTheGlobalGateAndTickingBringsItBack(): void
    {
        $this->saveGlobal(true);
        $this->saveGlobal(false);

        self::assertSame(ActiveRules::MODE_PER_LISTING, $this->setting('rules_mode'));
        self::assertNull($this->gateOn(3), 'Unticked: no global gate on listing 3');
        self::assertNull($this->gateOn(9), 'or on a listing with no row');
        self::assertSame('2:1', $this->gateOn(4), 'Listing 4 keeps its own rules either way');

        $this->saveGlobal(true);

        self::assertSame(ActiveRules::MODE_EVERY_LISTING, $this->setting('rules_mode'));
        self::assertSame('0:2', $this->gateOn(3), 'Ticked again: the global gate is back');
    }

    /**
     * The page shows the checkbox from rules_mode, which before Migration 119 runs
     * follows the old setting (ActiveRules::modeFrom()). Once saved, rules_mode wins
     * over a leftover old value.
     */
    public function testTheCheckboxShowsTheSwitch(): void
    {
        $repo = new \Luster\Repositories\SiteSettingsRepo($this->app->getDatabase());
        $repo->set('rules_global_gate_enabled', '1');
        self::assertSame(ActiveRules::MODE_EVERY_LISTING, ActiveRules::modeFrom($repo), 'Not migrated yet: the old tick still counts');

        $this->saveGlobal(false);
        self::assertSame(ActiveRules::MODE_PER_LISTING, ActiveRules::modeFrom($repo), 'Saved unticked: rules_mode wins over the leftover');
        self::assertNull($this->gateOn(3));
    }
}
