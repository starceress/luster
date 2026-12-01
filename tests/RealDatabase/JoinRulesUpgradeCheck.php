<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Addons\Rules\ActiveRules;
use Luster\Addons\Rules\RulesRepo;
use Luster\Repositories\SiteSettingsRepo;

/**
 * Join Rules plan, J2: updating a real install to Migration 119 changes nothing fans
 * see. It installs v1.0.0-6 (the last version before the migration), saves rules of
 * every kind the plan's "Every existing site stays the same" table lists, puts today's
 * code on and runs the real migration page, then checks:
 *
 * - lstr_rules has use_global and ask_agreement with the right definitions, and every
 *   row keeps its id, version and text (so nobody is asked to agree again);
 * - rules_mode is written from Gate Enabled (ticked: every_listing), and only once;
 * - each listing's fans get the same rules as before, through ActiveRules and through
 *   the real rules gate embed;
 * - with Gate Enabled unticked, the migration writes per_listing instead;
 * - the switch on the real Join Rules page (J3) turns the global gate on every listing
 *   on and off, refuses "Every listing has rules" while the global rules have no text and
 *   a post without the security token, and "No listing has rules" stops every gate; the
 *   Global Rules Template's "Fans must agree" turns the global gate off and on;
 * - pressing Enable on the Add-ons page puts the two columns back on a table that lost
 *   them (RulesAddon::install()).
 *
 * Its rows use listing numbers no real listing has: lstr_rules has no foreign key, and
 * the gate draws with blank listing tokens.
 */
final class JoinRulesUpgradeCheck
{
    private const OWN      = 9001; // its own rules, switched on, with text
    private const OFF      = 9002; // its own rules, switched off
    private const BLANK    = 9003; // switched on with no text (what bulk Enable left)
    private const NO_ROW   = 9004; // no row at all
    private const IMPORTED = 9005; // the Listing Admin importer's INSERT (fanlisting_id, body)

    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('Join Rules: updating to Migration 119');

        $site->useCodeFrom('v1.0.0-6');
        $site->startWebServer();
        $site->runInstaller();

        $pdo = $site->pdo();
        $pdo->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled, version) VALUES (?, 'Be kind to the moon.', 1, 2)")->execute([self::OWN]);
        $pdo->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (?, 'Be kind to the stars.', 0)")->execute([self::OFF]);
        $pdo->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (?, '', 1)")->execute([self::BLANK]);
        $pdo->prepare("INSERT INTO lstr_rules (fanlisting_id, body) VALUES (?, 'Imported rules.')")->execute([self::IMPORTED]);
        foreach (['rules_global_body' => 'Be kind to the sun.', 'rules_global_gate_enabled' => '1', 'rules_global_version' => '3'] as $key => $value) {
            $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                ->execute([$key, $value]);
        }
        $rowsBefore = self::rows($site);

        $site->useCurrentCode();
        $site->logIn();
        $run = $site->runMigrations();
        $report->check('the migrations run with no errors', $run['errors'] === [], implode(' | ', $run['errors']));

        // 1. The columns, and nothing else about the rows changed.
        $columns = $site->rows(
            "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS dflt
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lstr_rules' AND COLUMN_NAME IN ('use_global', 'ask_agreement')
             ORDER BY COLUMN_NAME"
        );
        $shape = array_map(static fn(array $c): string => $c['name'] . ' ' . $c['type'] . ' ' . $c['nullable'] . ' ' . trim((string) $c['dflt'], "'"), $columns);
        $report->check(
            'lstr_rules gets use_global (default 0) and ask_agreement (default 1), neither NULL',
            $shape === ['ask_agreement tinyint(1) NO 1', 'use_global tinyint(1) NO 0'],
            implode(', ', $shape),
        );
        $rowsAfter = self::rows($site);
        $kept = array_map(static fn(array $r): array => array_diff_key($r, ['use_global' => 1, 'ask_agreement' => 1]), $rowsAfter);
        $report->check('every row keeps its id, version, text and switch', $kept === $rowsBefore, json_encode(['before' => $rowsBefore, 'after' => $kept]));
        $report->check(
            'every row is Custom, asking fans to agree, as it was',
            array_unique(array_column($rowsAfter, 'use_global')) === ['0'] && array_unique(array_column($rowsAfter, 'ask_agreement')) === ['1'],
            json_encode($rowsAfter),
        );

        // 2. The switch for every listing, from Gate Enabled.
        $report->check('Gate Enabled ticked becomes "Every listing has rules"', self::setting($site, 'rules_mode') === 'every_listing', (string) self::setting($site, 'rules_mode'));

        // 3. What fans get: the same as before the update.
        $everyListing = [
            self::OWN      => '%d:2',  // its own, at its version
            self::OFF      => '0:3',   // the global rules
            self::BLANK    => '0:3',
            self::NO_ROW   => '0:3',
            self::IMPORTED => '%d:1',  // its own
        ];
        self::checkFansGet($report, $site, $everyListing, 'Gate Enabled ticked');
        self::checkGate($report, $site, self::NO_ROW, 'Be kind to the sun.', 'a listing with no rules of its own gets the global gate');
        self::checkGate($report, $site, self::OWN, 'Be kind to the moon.', 'a listing with its own rules gets its own gate');

        // 4. Once is enough: running it again doesn't redo the switch.
        $pdo->prepare("UPDATE lstr_site_settings SET setting_value = '0' WHERE setting_key = 'rules_global_gate_enabled'")->execute();
        $again = $site->runMigrations();
        $report->check(
            'running the migrations again leaves the switch alone',
            $again['errors'] === [] && $again['applied'] === 0 && self::setting($site, 'rules_mode') === 'every_listing',
            'applied ' . $again['applied'] . ', rules_mode ' . self::setting($site, 'rules_mode'),
        );

        // 5. From an install with Gate Enabled unticked: per listing.
        $pdo->prepare("DELETE FROM lstr_site_settings WHERE setting_key = 'rules_mode'")->execute();
        $pdo->prepare('DELETE FROM lstr_migrations WHERE migration_number = 119')->execute();
        $unticked = $site->runMigrations();
        $report->check(
            'Gate Enabled unticked becomes "Choose per listing"',
            $unticked['errors'] === [] && self::setting($site, 'rules_mode') === 'per_listing',
            implode(' | ', $unticked['errors']) . ' rules_mode ' . self::setting($site, 'rules_mode'),
        );
        $perListing = [self::OWN => '%d:2', self::OFF => null, self::BLANK => null, self::NO_ROW => null, self::IMPORTED => '%d:1'];
        self::checkFansGet($report, $site, $perListing, 'Gate Enabled unticked');
        self::checkGate($report, $site, self::NO_ROW, '', 'then a listing with no rules of its own gets no gate');

        // 6. The switch on the real Join Rules page (J3), and "Fans must agree" on the
        //    real Global Rules Template.
        $page = $site->browser->get('/public/admin/rules');
        $checked = static fn(string $html, string $value): bool => (bool) preg_match('/name="rules_mode" value="' . $value . '"[^>]*\bchecked\b/', $html);
        $report->check('the Join Rules page opens with its switch on "Choose per listing"', $page->status === 200 && $checked($page->body, 'per_listing'), $page->excerpt());

        $site->browser->post('/public/admin/rules/mode', ['rules_mode' => 'every_listing']);
        $report->check('the switch saves "Every listing has rules"', self::setting($site, 'rules_mode') === 'every_listing', (string) self::setting($site, 'rules_mode'));
        self::checkGate($report, $site, self::NO_ROW, 'Be kind to the sun.', 'and the global gate is back');
        $report->check('the page shows it', $checked($site->browser->get('/public/admin/rules')->body, 'every_listing'));

        $site->browser->post('/public/admin/rules/mode', ['rules_mode' => 'per_listing', '_csrf' => 'not-the-token']);
        $report->check('a switch sent without the right security token changes nothing', self::setting($site, 'rules_mode') === 'every_listing', (string) self::setting($site, 'rules_mode'));

        $pdo->prepare("UPDATE lstr_site_settings SET setting_value = '' WHERE setting_key = 'rules_global_body'")->execute();
        $site->browser->get('/public/admin/rules');
        $site->browser->post('/public/admin/rules/mode', ['rules_mode' => 'per_listing']);
        $site->browser->post('/public/admin/rules/mode', ['rules_mode' => 'every_listing']);
        $report->check('"Every listing has rules" is refused while the global rules have no text', self::setting($site, 'rules_mode') === 'per_listing', (string) self::setting($site, 'rules_mode'));
        $pdo->prepare("UPDATE lstr_site_settings SET setting_value = 'Be kind to the sun.' WHERE setting_key = 'rules_global_body'")->execute();

        self::checkGate($report, $site, self::NO_ROW, '', '"Choose per listing" stops the global gate');
        self::checkGate($report, $site, self::OWN, 'Be kind to the moon.', 'while a listing\'s own rules stay');

        $site->browser->get('/public/admin/rules');
        $site->browser->post('/public/admin/rules/mode', ['rules_mode' => 'off']);
        self::checkGate($report, $site, self::OWN, '', '"No listing has rules" stops every gate');
        $site->browser->post('/public/admin/rules/mode', ['rules_mode' => 'every_listing']);

        $form = $site->browser->get('/public/admin/rules/global');
        $asks = static fn(string $html): bool => (bool) preg_match('/id="global-rules-ask-agreement"[^>]*\bchecked\b/', $html);
        $report->check('the Global Rules Template shows "Fans must agree" ticked', $form->status === 200 && $asks($form->body), $form->excerpt());
        $site->browser->post('/public/admin/rules/global', ['body' => 'Be kind to the sun.', 'gate_type' => 'checkbox', 'gate_label' => '']);
        $report->check('unticking it saves that the global rules ask nothing', self::setting($site, 'rules_global_ask_agreement') === '0', (string) self::setting($site, 'rules_global_ask_agreement'));
        self::checkGate($report, $site, self::NO_ROW, '', 'so the global rules draw no gate');
        $site->browser->post('/public/admin/rules/global', ['body' => 'Be kind to the sun.', 'gate_type' => 'checkbox', 'gate_label' => '', 'ask_agreement' => '1']);
        self::checkGate($report, $site, self::NO_ROW, 'Be kind to the sun.', 'and ticking it brings the gate back');
        $site->browser->post('/public/admin/rules/mode', ['rules_mode' => 'per_listing']);

        // 7. Enable on the Add-ons page puts the columns on a table that lacks them.
        $pdo->exec('ALTER TABLE `lstr_rules` DROP COLUMN `ask_agreement`, DROP COLUMN `use_global`');
        $site->browser->get('/public/admin/addons');
        $site->browser->post('/public/admin/addons/uninstall', ['addon_key' => 'Rules']);
        $site->browser->get('/public/admin/addons');
        $site->browser->post('/public/admin/addons/install', ['addon_key' => 'Rules']);
        $back = (int) $site->value(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lstr_rules' AND COLUMN_NAME IN ('use_global', 'ask_agreement')"
        );
        $report->check('Enable on the Add-ons page adds both columns to a table without them', $back === 2, "{$back} of 2");
        self::checkFansGet($report, $site, $perListing, 'after Enable');

        FreshInstallCheck::checkNothingWasLogged($report, $site);
        $site->stopWebServer();
    }

    /**
     * What each listing's fans are asked to agree to, by fingerprint: "%d" stands for
     * the listing's own row id, null for nothing.
     *
     * @param array<int, string|null> $expected
     */
    private static function checkFansGet(Report $report, LusterSite $site, array $expected, string $label): void
    {
        $db     = $site->luster();
        $active = new ActiveRules(new RulesRepo($db), new SiteSettingsRepo($db), true);
        $ids    = array_column($site->rows('SELECT id, fanlisting_id FROM lstr_rules'), 'id', 'fanlisting_id');

        $got = $want = [];
        foreach ($expected as $listing => $fingerprint) {
            $want[$listing] = $fingerprint === null ? null : sprintf($fingerprint, (int) ($ids[$listing] ?? 0));
            $got[$listing]  = $active->toAgreeTo($listing)?->fingerprint();
        }
        $report->check("{$label}: every listing's fans get the rules they got before", $got === $want, json_encode(['want' => $want, 'got' => $got]));
    }

    /**
     * The rules gate embed on an owner's page, as a new visitor sees it: showing $shows,
     * or with $shows '' printing nothing at all (no gate, and no error either).
     */
    private static function checkGate(Report $report, LusterSite $site, int $listing, string $shows, string $what): void
    {
        $page = (new Browser($site->url))->get('/embed-host.php?embed=rules-gate&listing=' . $listing);
        $ok   = $page->status === 200 && ($shows === '' ? trim($page->body) === '' : str_contains($page->body, $shows));
        $report->check($what, $ok, $page->excerpt());
    }

    /** @return list<array<string, string>> */
    private static function rows(LusterSite $site): array
    {
        return array_map(
            static fn(array $r): array => array_map('strval', $r),
            $site->rows('SELECT * FROM lstr_rules ORDER BY fanlisting_id'),
        );
    }

    private static function setting(LusterSite $site, string $key): ?string
    {
        $value = $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?', [$key]);

        return $value === false || $value === null ? null : (string) $value;
    }
}
