<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Rules\ActiveRules;
use Luster\Addons\Rules\RulesRepo;
use Luster\Core\Database;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PHPUnit\Framework\TestCase;

/**
 * ActiveRules is the one place that decides which Join Rules a fan gets: the listing's
 * own rules when they're enabled and not blank, else the global rules when Gate Enabled
 * is ticked and their text isn't blank, else none. The gate, the agree step, the join
 * form's check and the Code Snippets row all ask it, so these cases are what all of
 * them do.
 */
final class ActiveRulesTest extends TestCase
{
    private const RULES_TABLE = <<<SQL
CREATE TABLE lstr_rules (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    fanlisting_id INTEGER NOT NULL UNIQUE,
    body          TEXT    NOT NULL,
    enabled       INTEGER NOT NULL DEFAULT 1,
    list_style    TEXT    NOT NULL DEFAULT 'numbered',
    gate_type     TEXT    NOT NULL DEFAULT 'checkbox',
    gate_label    TEXT    NOT NULL DEFAULT '',
    version       INTEGER NOT NULL DEFAULT 1,
    updated_at    TEXT    NOT NULL DEFAULT '2025-01-01 00:00:00'
)
SQL;

    private const SETTINGS_TABLE = 'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)';

    private static function database(bool $rulesTable = true, bool $settingsTable = true): Database
    {
        $ddl = [];
        if ($rulesTable) {
            $ddl[] = self::RULES_TABLE;
        }
        if ($settingsTable) {
            $ddl[] = self::SETTINGS_TABLE;
        }

        return SqliteDatabase::make(implode(";\n", $ddl));
    }

    private static function active(Database $db, bool $addonOn = true): ActiveRules
    {
        return new ActiveRules(new RulesRepo($db), new SiteSettingsRepo($db), $addonOn);
    }

    /** Listing 1's own row: none, switched off, switched on with no text, or switched on with text. */
    private static function ownRow(Database $db, string $row): void
    {
        $values = match ($row) {
            'none'          => null,
            'disabled'      => ['Be kind to the moon.', 0],
            'enabled blank' => ["  \n ", 1],
            'enabled'       => ['Be kind to the moon.', 1],
        };
        if ($values === null) {
            return;
        }
        $db->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled, gate_type, gate_label, version) VALUES (1, ?, ?, 'button', 'Onward', 3)")
            ->execute($values);
    }

    /** @param array<string, string> $settings */
    private static function settings(Database $db, array $settings): void
    {
        foreach ($settings as $key => $value) {
            $db->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
        }
    }

    private const GLOBAL_ON = [
        'rules_global_body'         => "  Be kind to the sun.\n",
        'rules_global_gate_enabled' => '1',
        'rules_global_gate_type'    => 'checkbox',
        'rules_global_gate_label'   => 'I agree',
        'rules_global_version'      => '4',
    ];

    /**
     * Every kind of row the listing can have, with Gate Enabled on and off. Only an
     * enabled row with text is the listing's own; anything else falls back to the
     * global rules, which apply only while Gate Enabled is on.
     *
     * @return array<string, array{string, bool, string|null}>
     */
    public static function rowsAndGate(): array
    {
        return [
            'no row, gate on'              => ['none', true, 'global'],
            'no row, gate off'             => ['none', false, null],
            'disabled row, gate on'        => ['disabled', true, 'global'],
            'disabled row, gate off'       => ['disabled', false, null],
            'enabled blank row, gate on'   => ['enabled blank', true, 'global'],
            'enabled blank row, gate off'  => ['enabled blank', false, null],
            'enabled row, gate on'         => ['enabled', true, 'own'],
            'enabled row, gate off'        => ['enabled', false, 'own'],
        ];
    }

    /** @dataProvider rowsAndGate */
    public function testWhichRulesApply(string $row, bool $gateOn, ?string $expected): void
    {
        $db = self::database();
        self::ownRow($db, $row);
        self::settings($db, ['rules_global_gate_enabled' => $gateOn ? '1' : '0'] + self::GLOBAL_ON);

        $rules = self::active($db)->forListing(1);

        if ($expected === null) {
            self::assertNull($rules);
            return;
        }
        self::assertNotNull($rules);
        self::assertSame(1, $rules->fanlistingId);
        self::assertTrue($rules->enabled);
        if ($expected === 'own') {
            self::assertSame('Be kind to the moon.', $rules->body);
            self::assertSame('1:3', $rules->fingerprint(), 'The row id and its version');
            self::assertSame('button', $rules->gateType);
            self::assertSame('Onward', $rules->gateLabel);
            return;
        }
        self::assertSame('Be kind to the sun.', $rules->body, 'The global text, trimmed');
        self::assertSame('0:4', $rules->fingerprint(), 'Global rules are id 0, at the global version');
        self::assertSame('checkbox', $rules->gateType);
        self::assertSame('I agree', $rules->gateLabel);
    }

    public function testTheGlobalRulesNeedText(): void
    {
        $db = self::database();
        self::settings($db, ['rules_global_body' => " \n\t "] + self::GLOBAL_ON);

        self::assertNull(self::active($db)->forListing(1));
    }

    public function testGateEnabledHasToBeSetForTheGlobalRules(): void
    {
        $db       = self::database();
        $settings = self::GLOBAL_ON;
        unset($settings['rules_global_gate_enabled']);
        self::settings($db, $settings);

        self::assertNull(self::active($db)->forListing(1), 'Never saved counts as off');
    }

    public function testTheGlobalRulesFillInWhatWasNeverSaved(): void
    {
        $db = self::database();
        self::settings($db, ['rules_global_body' => 'Be kind to the sun.', 'rules_global_gate_enabled' => '1']);

        $rules = self::active($db)->forListing(2);

        self::assertNotNull($rules);
        self::assertSame(2, $rules->fanlistingId, 'The listing asked about');
        self::assertSame('0:1', $rules->fingerprint(), 'Version 1');
        self::assertSame('checkbox', $rules->gateType);
        self::assertSame('', $rules->gateLabel);
    }

    public function testTheListingsOwnRulesAreOnlyForThatListing(): void
    {
        $db = self::database();
        self::ownRow($db, 'enabled');
        self::settings($db, self::GLOBAL_ON);

        $other = self::active($db)->forListing(2);

        self::assertNotNull($other);
        self::assertSame('0:4', $other->fingerprint(), 'Listing 2 has no row, so it gets the global rules');
    }

    public function testNothingWhileTheAddonIsOff(): void
    {
        $db = self::database();
        self::ownRow($db, 'enabled');
        self::settings($db, self::GLOBAL_ON);

        self::assertNull(self::active($db, false)->forListing(1), 'Not its own rules');
        self::assertNull(self::active($db, false)->forListing(2), 'and not the global ones');
    }

    public function testNothingForNoListing(): void
    {
        $db = self::database();
        self::settings($db, self::GLOBAL_ON);

        self::assertNull(self::active($db)->forListing(0));
        self::assertNull(self::active($db)->forListing(-1));
    }

    /** The global rules aren't kept in lstr_rules, so they still apply without it. */
    public function testAMissingRulesTableDoesntThrow(): void
    {
        $on = self::database(rulesTable: false);
        self::settings($on, self::GLOBAL_ON);
        $off = self::database(rulesTable: false);
        self::settings($off, ['rules_global_gate_enabled' => '0'] + self::GLOBAL_ON);

        self::assertSame('0:4', self::active($on)->forListing(1)?->fingerprint(), 'Gate Enabled on: the global rules');
        self::assertNull(self::active($off)->forListing(1), 'Gate Enabled off: none');
    }

    public function testAMissingSettingsTableDoesntThrow(): void
    {
        $db = self::database(settingsTable: false);
        self::ownRow($db, 'enabled');

        self::assertSame('1:3', self::active($db)->forListing(1)?->fingerprint(), 'Its own rules still apply');
        self::assertNull(self::active($db)->forListing(2), 'and there are no global ones');
    }

    public function testNoTablesAtAllMeansNoRules(): void
    {
        $db = self::database(rulesTable: false, settingsTable: false);

        self::assertNull(self::active($db)->forListing(1));
    }
}
