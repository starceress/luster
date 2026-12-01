<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Rules\Controllers\RulesAdminController;
use Luster\Addons\Rules\RulesRepo;
use Luster\Addons\Rules\RuleSet;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Models\Listing;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Join Rules plan, J4: Edit Listing's Forms tab, Join Rules section. It shows the rules
 * editor only when the listing has Custom rules (and without the Off / Global / Custom
 * choice, which is made on the listing's own rules page); otherwise a line says where
 * the listing's rules come from and links to where that's changed. A save from the
 * Forms tab never changes the choice, even from a tab opened before the choice changed.
 *
 * The section is the real template (addons/rules/edit.php, included by Edit Listing)
 * drawn through the app's View, and the saves go through the real controller on SQLite.
 * Separate processes: the template includes its token list through LUSTER_BASE.
 */
final class RulesFormsTabTest extends TestCase
{
    private const LISTING = 3;

    private Application $app;
    private TracingPdo $pdo;

    protected function setUp(): void
    {
        $_SESSION = ['lstr_admin_id' => 1];
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_rules_forms_' . uniqid('', true) . '.php';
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
            "INSERT INTO owned (listingid, title, subject) VALUES (3, 'Moon FL', 'The Moon')",
            "CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)",
            "INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('rules_global_body', 'Be kind to the sun.')",
            "CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, installed_at TEXT NULL)",
            "INSERT INTO lstr_addons (addon_key) VALUES ('Rules')",
            "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1, gate_type TEXT NOT NULL DEFAULT 'checkbox', gate_label TEXT NOT NULL DEFAULT '',
                use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
                version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)",
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
    }

    /**
     * The Forms tab's Join Rules section, as Edit Listing draws it.
     */
    private function formsTab(?RuleSet $rules, string $mode = 'per_listing', bool $embedded = true): string
    {
        return $this->app->getView()->render('admin/addons/rules/edit.php', [
            'listing'          => Listing::fromRow(['listingid' => self::LISTING, 'title' => 'Moon FL', 'subject' => 'The Moon']),
            'listing_id'       => self::LISTING,
            'rules'            => $rules,
            'rules_mode'       => $mode,
            'global_has_text'  => true,
            'error'            => '',
            'success'          => '',
            'base_url'         => 'https://luster.test',
            'csrf_token'       => 'token',
            '_rules_embedded'  => $embedded,
        ]);
    }

    private static function rules(bool $enabled, bool $useGlobal, string $body = 'Be kind to the moon.'): RuleSet
    {
        return new RuleSet(id: 7, fanlistingId: self::LISTING, body: $body, enabled: $enabled, version: 1, updatedAt: '',
            useGlobal: $useGlobal);
    }

    /** @runInSeparateProcess */
    public function testTheSectionSaysWhereTheRulesComeFrom(): void
    {
        $ownPage = 'href="https://luster.test/admin/rules/3/edit"';
        $cases = [
            'no rules, per listing'          => [null, 'per_listing', 'Join Rules are not currently enabled for this listing', $ownPage],
            'switched off, per listing'      => [self::rules(false, false), 'per_listing', 'Join Rules are not currently enabled for this listing', $ownPage],
            'custom with no text'            => [self::rules(true, false, ''), 'per_listing', 'Join Rules are not currently enabled for this listing', $ownPage],
            'use the global rules'           => [self::rules(true, true), 'per_listing', 'This listing uses the global rules.', 'href="https://luster.test/admin/rules/global"'],
            'off, every listing has rules'   => [null, 'every_listing', 'because &ldquo;Every listing has rules&rdquo; is on', 'href="https://luster.test/admin/rules/global"'],
            'custom, but no listing has any' => [self::rules(true, false), 'off', 'Join Rules are off for every listing right now', 'href="https://luster.test/admin/rules"'],
        ];

        foreach ($cases as $label => [$rules, $mode, $says, $link]) {
            $html = $this->formsTab($rules, $mode);
            self::assertStringContainsString($says, $html, $label);
            self::assertStringContainsString($link, $html, "{$label}: links to where it's changed");
            self::assertStringNotContainsString('<textarea', $html, "{$label}: no editor");
            self::assertStringNotContainsString('name="rules_choice"', $html, $label);
        }
    }

    /** @runInSeparateProcess */
    public function testCustomRulesGetTheEditorWithoutTheChoice(): void
    {
        foreach (['per_listing', 'every_listing'] as $mode) {
            $html = $this->formsTab(self::rules(true, false), $mode);

            self::assertStringContainsString('id="rules-body"', $html, "{$mode}: the editor");
            self::assertStringContainsString('Be kind to the moon.', $html);
            self::assertStringContainsString('id="rules-ask-agreement"', $html, 'with "Fans must agree"');
            self::assertStringContainsString('name="_redirect_to_listing" value="3"', $html, 'and the way back to Edit Listing');
            self::assertStringNotContainsString('name="rules_choice"', $html, 'but not the Off / Global / Custom choice');
            self::assertStringNotContainsString('id="rules-custom-part" hidden', $html, 'and the Custom part shows');
            self::assertStringNotContainsString('not currently enabled', $html);
        }

        $standalone = $this->formsTab(self::rules(true, false), 'per_listing', false);
        self::assertStringContainsString('name="rules_choice"', $standalone, 'The listing\'s own rules page keeps the choice');
    }

    /**
     * The trap in the plan: the Forms tab's form sends no choice, so its save must keep
     * the listing's choice, also from a tab opened while the listing was Custom and saved
     * after the choice was changed to Use the global rules elsewhere. Only the custom
     * text and gate settings change.
     *
     * @runInSeparateProcess
     */
    public function testAFormsTabSaveKeepsTheChoiceEvenFromAStaleTab(): void
    {
        $repo = new RulesRepo($this->app->getDatabase());
        $repo->upsert(self::LISTING, 'Be kind to the moon.', true, 'checkbox', '', false, true);

        // The tab is opened while the listing is Custom: these are the fields it sends.
        $fields = self::formFields($this->formsTab($repo->getForListing(self::LISTING)));
        self::assertArrayNotHasKey('rules_choice', $fields);

        // Elsewhere, the listing is switched to Use the global rules.
        $controller = new RulesAdminController($this->app);
        $controller->editSave(self::post(['rules_choice' => 'global']), ['id' => (string) self::LISTING]);
        self::assertTrue($repo->getForListing(self::LISTING)?->useGlobal);

        // The old tab is saved, with new text and gate settings.
        $fields['body']       = 'Be very kind to the moon.';
        $fields['gate_type']  = 'button';
        $fields['gate_label'] = 'Onward';
        $response = $controller->editSave(self::post($fields), ['id' => (string) self::LISTING]);

        $row = $repo->getForListing(self::LISTING);
        self::assertSame('https://luster.test/admin/listings/3/edit?tab=rules', $response->getRedirectUrl(), 'Back to the Forms tab');
        self::assertTrue($row?->enabled, 'Still on');
        self::assertTrue($row?->useGlobal, 'Still Use the global rules');
        self::assertSame(['Be very kind to the moon.', 'button', 'Onward'], [$row?->body, $row?->gateType, $row?->gateLabel], 'The custom text and gate saved');
        self::assertTrue($row?->askAgreement);

        // And from a Custom listing's own tab, a save keeps it Custom and on.
        $repo->upsert(self::LISTING, 'Be kind to the moon.', true, 'checkbox', '', false, true);
        $fresh = self::formFields($this->formsTab($repo->getForListing(self::LISTING)));
        unset($fresh['ask_agreement']); // unticked
        $controller->editSave(self::post($fresh), ['id' => (string) self::LISTING]);
        $row = $repo->getForListing(self::LISTING);
        self::assertSame([true, false, false], [$row?->enabled, $row?->useGlobal, $row?->askAgreement], 'Custom, on, and "Fans must agree" now off');
    }

    /** @param array<string, string> $body */
    private static function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    /**
     * What a browser sends from the rules editor's form: every named input (a checkbox
     * only when checked), textarea and select.
     *
     * @return array<string, string>
     */
    private static function formFields(string $html): array
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        $form = null;
        foreach ($doc->getElementsByTagName('form') as $candidate) {
            if (str_ends_with($candidate->getAttribute('action'), '/admin/rules/3/edit')) {
                $form = $candidate;
            }
        }
        self::assertNotNull($form, 'The editor\'s form');

        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            $type = strtolower($input->getAttribute('type'));
            if ($name === '' || (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
                continue;
            }
            $fields[$name] = $input->getAttribute('value');
        }
        foreach ($form->getElementsByTagName('textarea') as $textarea) {
            $fields[$textarea->getAttribute('name')] = $textarea->textContent;
        }
        foreach ($form->getElementsByTagName('select') as $select) {
            $value = null;
            foreach ($select->getElementsByTagName('option') as $option) {
                $value ??= $option->getAttribute('value');
                if ($option->hasAttribute('selected')) {
                    $value = $option->getAttribute('value');
                }
            }
            $fields[$select->getAttribute('name')] = (string) $value;
        }

        return $fields;
    }
}
