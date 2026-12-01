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
 * ActiveRules is the one place that decides which Join Rules a fan gets and whether
 * they have to agree first (Join Rules plan, "The new model"): the every-listing
 * switch (rules_mode), then the listing's own choice (Off / Use the global rules /
 * Custom), then each set of rules' "fans must agree". The gate, the agree step, the
 * join form's check and the Code Snippets row all ask it, so these cases are what all
 * of them do.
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
    use_global    INTEGER NOT NULL DEFAULT 0,
    ask_agreement INTEGER NOT NULL DEFAULT 1,
    version       INTEGER NOT NULL DEFAULT 1,
    updated_at    TEXT    NOT NULL DEFAULT '2025-01-01 00:00:00'
)
SQL;

    /** The table before Migration 119 (no use_global, no ask_agreement). */
    private const RULES_TABLE_BEFORE_119 = <<<SQL
CREATE TABLE lstr_rules (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    fanlisting_id INTEGER NOT NULL UNIQUE,
    body          TEXT    NOT NULL,
    enabled       INTEGER NOT NULL DEFAULT 1,
    gate_type     TEXT    NOT NULL DEFAULT 'checkbox',
    gate_label    TEXT    NOT NULL DEFAULT '',
    version       INTEGER NOT NULL DEFAULT 1,
    updated_at    TEXT    NOT NULL DEFAULT '2025-01-01 00:00:00'
)
SQL;

    private const SETTINGS_TABLE = 'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)';

    /** The global rules, as the Global Rules Template page saves them. */
    private const GLOBAL_RULES = [
        'rules_global_body'       => "  Be kind to the sun.\n",
        'rules_global_gate_type'  => 'checkbox',
        'rules_global_gate_label' => 'I agree',
        'rules_global_version'    => '4',
    ];

    private static function database(string $rulesTable = self::RULES_TABLE, bool $settingsTable = true): Database
    {
        $ddl = array_filter([$rulesTable, $settingsTable ? self::SETTINGS_TABLE : '']);

        return SqliteDatabase::make(implode(";\n", $ddl));
    }

    private static function active(Database $db, bool $addonOn = true): ActiveRules
    {
        return new ActiveRules(new RulesRepo($db), new SiteSettingsRepo($db), $addonOn);
    }

    /**
     * Listing 1's row, by the name the plan's tables use: none, off (switched off,
     * Custom text saved), off, kept global (switched off while on Use global), global,
     * custom, custom blank (switched on, no text: what bulk Enable can leave), custom
     * no agreement.
     */
    private static function ownRow(Database $db, string $row): void
    {
        $values = match ($row) {
            'none'                  => null,
            'off'                   => ['Be kind to the moon.', 0, 0, 1],
            'off, kept global'      => ['Be kind to the moon.', 0, 1, 1],
            'global'                => ['Be kind to the moon.', 1, 1, 1],
            'custom'                => ['Be kind to the moon.', 1, 0, 1],
            'custom blank'          => ["  \n ", 1, 0, 1],
            'custom no agreement'   => ['Be kind to the moon.', 1, 0, 0],
        };
        if ($values === null) {
            return;
        }
        $db->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled, use_global, ask_agreement, gate_type, gate_label, version)
                      VALUES (1, ?, ?, ?, ?, 'button', 'Onward', 3)")
            ->execute($values);
    }

    /** @param array<string, string> $settings */
    private static function settings(Database $db, array $settings): void
    {
        foreach ($settings as $key => $value) {
            $db->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
        }
    }

    /**
     * Every listing choice under each of the three switch positions: what the listing's
     * fans get ('own', 'global' or null).
     *
     * @return array<string, array{string, string, string|null}>
     */
    public static function modesAndChoices(): array
    {
        $expected = [
            ActiveRules::MODE_PER_LISTING => [
                'none' => null, 'off' => null, 'off, kept global' => null, 'global' => 'global',
                'custom' => 'own', 'custom blank' => null, 'custom no agreement' => 'own',
            ],
            ActiveRules::MODE_EVERY_LISTING => [
                'none' => 'global', 'off' => 'global', 'off, kept global' => 'global', 'global' => 'global',
                'custom' => 'own', 'custom blank' => 'global', 'custom no agreement' => 'own',
            ],
            ActiveRules::MODE_OFF => [
                'none' => null, 'off' => null, 'off, kept global' => null, 'global' => null,
                'custom' => null, 'custom blank' => null, 'custom no agreement' => null,
            ],
        ];

        $cases = [];
        foreach ($expected as $mode => $rows) {
            foreach ($rows as $row => $gets) {
                $cases["{$mode}, {$row}"] = [$mode, $row, $gets];
            }
        }

        return $cases;
    }

    /** @dataProvider modesAndChoices */
    public function testWhichRulesApply(string $mode, string $row, ?string $expected): void
    {
        $db = self::database();
        self::ownRow($db, $row);
        self::settings($db, ['rules_mode' => $mode] + self::GLOBAL_RULES);

        $rules = self::active($db)->forListing(1);

        if ($expected === null) {
            self::assertNull($rules);
            self::assertNull(self::active($db)->toAgreeTo(1), 'Nothing to agree to either');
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
            self::assertFalse($rules->useGlobal);
        } else {
            self::assertSame('Be kind to the sun.', $rules->body, 'The global text, trimmed');
            self::assertSame('0:4', $rules->fingerprint(), 'Global rules are id 0, at the global version');
            self::assertSame('checkbox', $rules->gateType);
            self::assertSame('I agree', $rules->gateLabel);
            self::assertTrue($rules->useGlobal);
        }

        $asks = $row !== 'custom no agreement';
        self::assertSame($asks, $rules->askAgreement);
        self::assertSame($asks ? $rules->fingerprint() : null, self::active($db)->toAgreeTo(1)?->fingerprint(), 'toAgreeTo() only when they ask');
    }

    /** The global rules ask for agreement unless rules_global_ask_agreement is '0'. */
    public function testTheGlobalRulesAgreementSetting(): void
    {
        $cases = [
            'saved as 1'  => [['rules_global_ask_agreement' => '1'], true],
            'saved as 0'  => [['rules_global_ask_agreement' => '0'], false],
            'never saved' => [[], true],
        ];
        foreach ($cases as $label => [$setting, $asks]) {
            $db = self::database();
            self::ownRow($db, 'global');
            self::settings($db, ['rules_mode' => ActiveRules::MODE_PER_LISTING] + self::GLOBAL_RULES + $setting);

            self::assertNotNull(self::active($db)->forListing(1), "{$label}: the listing has the global rules");
            self::assertSame($asks, self::active($db)->toAgreeTo(1) !== null, "{$label}: asks to agree");
        }
    }

    public function testUseGlobalRulesNeedsTheGlobalText(): void
    {
        foreach ([ActiveRules::MODE_PER_LISTING, ActiveRules::MODE_EVERY_LISTING] as $mode) {
            $db = self::database();
            self::ownRow($db, 'global');
            self::settings($db, ['rules_mode' => $mode, 'rules_global_body' => " \n\t "]);

            self::assertNull(self::active($db)->forListing(1), "{$mode}: blank global text is no rules, not the listing's own text");
        }
    }

    /**
     * Until Migration 119 writes rules_mode, Gate Enabled decides as it did: ticked is
     * the global rules on every listing without its own, anything else per listing.
     * A value rules_mode can't have counts as not set.
     *
     * @return array<string, array{array<string, string>, string}>
     */
    public static function modeSettings(): array
    {
        return [
            'per_listing saved'             => [['rules_mode' => 'per_listing', 'rules_global_gate_enabled' => '1'], ActiveRules::MODE_PER_LISTING],
            'every_listing saved'           => [['rules_mode' => 'every_listing'], ActiveRules::MODE_EVERY_LISTING],
            'off saved'                     => [['rules_mode' => 'off', 'rules_global_gate_enabled' => '1'], ActiveRules::MODE_OFF],
            'not set, Gate Enabled ticked'  => [['rules_global_gate_enabled' => '1'], ActiveRules::MODE_EVERY_LISTING],
            'not set, Gate Enabled not'     => [['rules_global_gate_enabled' => '0'], ActiveRules::MODE_PER_LISTING],
            'nothing saved (fresh install)' => [[], ActiveRules::MODE_PER_LISTING],
            'something else saved'          => [['rules_mode' => 'sometimes', 'rules_global_gate_enabled' => '1'], ActiveRules::MODE_EVERY_LISTING],
        ];
    }

    /**
     * @dataProvider modeSettings
     * @param array<string, string> $settings
     */
    public function testTheSwitchForEveryListing(array $settings, string $expected): void
    {
        $db = self::database();
        self::settings($db, $settings);

        self::assertSame($expected, ActiveRules::modeFrom(new SiteSettingsRepo($db)));
    }

    /** Before Migration 119, every row is Custom asking to agree, as it was. */
    public function testARowFromBeforeMigration119(): void
    {
        $db = self::database(self::RULES_TABLE_BEFORE_119);
        $db->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled, version) VALUES (1, 'Be kind to the moon.', 1, 2)")->execute();
        $db->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (2, 'Be kind to the moon.', 0)")->execute();
        self::settings($db, ['rules_global_gate_enabled' => '1'] + self::GLOBAL_RULES);

        self::assertSame('1:2', self::active($db)->toAgreeTo(1)?->fingerprint(), 'Its own rules, asking to agree');
        self::assertSame('0:4', self::active($db)->toAgreeTo(2)?->fingerprint(), 'Switched off, with Gate Enabled ticked: the global rules');
    }

    public function testTheGlobalRulesFillInWhatWasNeverSaved(): void
    {
        $db = self::database();
        self::settings($db, ['rules_mode' => ActiveRules::MODE_EVERY_LISTING, 'rules_global_body' => 'Be kind to the sun.']);

        $rules = self::active($db)->forListing(2);

        self::assertNotNull($rules);
        self::assertSame(2, $rules->fanlistingId, 'The listing asked about');
        self::assertSame('0:1', $rules->fingerprint(), 'Version 1');
        self::assertSame('checkbox', $rules->gateType);
        self::assertSame('', $rules->gateLabel);
        self::assertTrue($rules->askAgreement);
    }

    public function testTheListingsOwnRulesAreOnlyForThatListing(): void
    {
        $db = self::database();
        self::ownRow($db, 'custom');
        self::settings($db, ['rules_mode' => ActiveRules::MODE_EVERY_LISTING] + self::GLOBAL_RULES);

        self::assertSame('0:4', self::active($db)->forListing(2)?->fingerprint(), 'Listing 2 has no row, so it gets the global rules');
    }

    public function testNothingWhileTheAddonIsOff(): void
    {
        $db = self::database();
        self::ownRow($db, 'custom');
        self::settings($db, ['rules_mode' => ActiveRules::MODE_EVERY_LISTING] + self::GLOBAL_RULES);

        self::assertNull(self::active($db, false)->forListing(1), 'Not its own rules');
        self::assertNull(self::active($db, false)->forListing(2), 'and not the global ones');
        self::assertNull(self::active($db, false)->toAgreeTo(1));
    }

    public function testNothingForNoListing(): void
    {
        $db = self::database();
        self::settings($db, ['rules_mode' => ActiveRules::MODE_EVERY_LISTING] + self::GLOBAL_RULES);

        self::assertNull(self::active($db)->forListing(0));
        self::assertNull(self::active($db)->forListing(-1));
    }

    /** The global rules aren't kept in lstr_rules, so they still apply without it. */
    public function testAMissingRulesTableDoesntThrow(): void
    {
        $every = self::database('');
        self::settings($every, ['rules_mode' => ActiveRules::MODE_EVERY_LISTING] + self::GLOBAL_RULES);
        $perListing = self::database('');
        self::settings($perListing, ['rules_mode' => ActiveRules::MODE_PER_LISTING] + self::GLOBAL_RULES);

        self::assertSame('0:4', self::active($every)->forListing(1)?->fingerprint(), 'Every listing has rules: the global rules');
        self::assertNull(self::active($perListing)->forListing(1), 'Choose per listing: none');
    }

    public function testAMissingSettingsTableDoesntThrow(): void
    {
        $db = self::database(settingsTable: false);
        self::ownRow($db, 'custom');

        self::assertSame('1:3', self::active($db)->forListing(1)?->fingerprint(), 'Its own rules still apply (per listing)');
        self::assertNull(self::active($db)->forListing(2), 'and there are no global ones');
        self::assertSame(ActiveRules::MODE_PER_LISTING, ActiveRules::modeFrom(new SiteSettingsRepo($db)));
    }

    public function testNoTablesAtAllMeansNoRules(): void
    {
        $db = self::database('', false);

        self::assertNull(self::active($db)->forListing(1));
        self::assertNull(self::active($db)->toAgreeTo(1));
    }
}
