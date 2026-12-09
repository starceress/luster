<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\TemplateCheckController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Version;
use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Repositories\ListingSettingsRepo;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The Check button's endpoint (POST /admin/templates/check): which box a page's Preview
 * type means, what it reads from the database (the saved text, the listing's fields
 * and Country, the Global templates, the Join Rules and the emails), the browser's
 * positions, and what it refuses.
 */
final class TemplateCheckControllerTest extends TestCase
{
    private const TYPO = '<p>{fan_nmae}</p>';
    private const JOIN = "{field_name}\n{field_email}\n{captcha_block}\n{submit_button}";

    private PDO $pdo;
    private Application $app;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        defined('LUSTER_BASE') || define('LUSTER_BASE', $root);

        $cfgPath = (string) tempnam(sys_get_temp_dir(), 'lstr_template_check_');
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => '', 'site_name' => 'Test', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application($root, $cfgPath);
        unlink($cfgPath);

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, opened TEXT NULL)");
        $this->pdo->exec(self::settingsTableFromInstaller($root));
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE lstr_migrations (migration_number INTEGER PRIMARY KEY)');
        for ($n = 1; $n <= Version::LATEST_MIGRATION; $n++) {
            $this->pdo->prepare('INSERT INTO lstr_migrations (migration_number) VALUES (?)')->execute([$n]);
        }
        foreach ([1 => 'Moon FL', 2 => 'Star FL'] as $id => $title) {
            $this->pdo->prepare("INSERT INTO owned (listingid, title, url, email, subject, dbtable) VALUES (?, ?, 'https://fans.test/', 'owner@example.com', 'Moon', ?)")
                ->execute([$id, $title, 'fl_' . $id]);
            $this->pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id) VALUES (?)')->execute([$id]);
        }

        $property = new ReflectionProperty(Database::class, 'pdo');
        $property->setAccessible(true);
        $property->setValue($this->app->getDatabase(), $this->pdo);
    }

    public function testAListingBoxIsCheckedWithPositionsTheTextareaCounts(): void
    {
        // The browser sends line breaks as \r\n; the textarea counts \n, and UTF-16 units.
        $answer = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'members', 'template_html' => "caf\u{e9} \u{1F600}\r\n{fan_nmae}"]);

        self::assertTrue($answer['ok']);
        self::assertSame('box', $answer['source']);
        self::assertSame(['problem' => 1, 'check' => 0, 'tip' => 1], $answer['counts']);
        $typo = $answer['findings'][0];
        self::assertSame('unknown_token', $typo['code']);
        self::assertSame(8, $typo['start']);
        self::assertSame(10, $typo['length']);
        self::assertSame('{fan_nmae}', $typo['text']);
        self::assertSame(2, $typo['line']);
        self::assertSame('Did you mean {fan_name}?', $typo['suggestion']);
    }

    public function testWhatsNewIsSaidAgainstTheSavedText(): void
    {
        $fresh = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'members', 'template_html' => self::TYPO]);
        self::assertTrue($fresh['findings'][0]['new']);
        self::assertSame(2, $fresh['new']);

        $this->pdo->prepare('UPDATE lstr_fanlisting_settings SET members_template = ? WHERE fanlisting_id = ?')->execute([self::TYPO, 1]);
        $saved = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'members', 'template_html' => "<h2>Hi</h2>\n" . self::TYPO]);
        self::assertFalse($saved['findings'][0]['new']);
        self::assertSame(0, $saved['new']);

        // The Codes and Success Message boxes are read from their own columns.
        $this->pdo->prepare('UPDATE lstr_fanlisting_settings SET codes_template = ?, success_template = ? WHERE fanlisting_id = ?')
            ->execute(['{each_code}{code_nmae}{/each_code}', '{if_joined_pending}{fan_nmae}{/if_joined_pending}', 1]);
        foreach (['codes' => '{each_code}{code_nmae}{/each_code}', 'success' => '{if_joined_pending}{fan_nmae}{/if_joined_pending}'] as $type => $text) {
            $answer = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => $type, 'template_html' => 'x' . $text]);
            self::assertSame(0, $answer['new'], $type);
            self::assertNotSame([], $answer['findings'], $type);
        }
    }

    public function testAnOldBuiltInMembersTemplateCountsAsNothingSaved(): void
    {
        // The editor shows it as the Global template, so a finding the Global template has isn't new.
        $old = '<div class="fl-member-list">' . "\n" . '{each_member}' . "\n" . '<div class="fl-member-item">'
            . "\n" . '  {if_fan_url}<a class="fl-member-name" href="{fan_url}" rel="noopener noreferrer">{fan_name}</a>{/if_fan_url}{if_no_fan_url}<span class="fl-member-name">{fan_name}</span>{/if_no_fan_url}'
            . "\n" . '  {if_fan_country}<span class="fl-member-country">{fan_country}</span>{/if_fan_country}'
            . "\n" . '</div>' . "\n" . '{/each_member}' . "\n" . '</div>';
        $global = '{each_member}' . self::TYPO . '{/each_member}';
        $this->setting('listing_default_members_template', $global);
        $this->pdo->prepare('UPDATE lstr_fanlisting_settings SET members_template = ? WHERE fanlisting_id = ?')->execute([$old, 1]);

        $answer = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'members', 'template_html' => $global . '<p>Hi</p>']);
        self::assertSame('box', $answer['source']);
        self::assertSame(['unknown_token'], array_column($answer['findings'], 'code'));
        self::assertSame(0, $answer['new']);
    }

    public function testABoxSaveLeavesEmptyIsCheckedAsTheTemplateTheListingThenUses(): void
    {
        $this->setting('listing_default_stats_template', '<p>{stat_apprvoed}</p>');
        $stats = ['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'stats'];

        // Luster's built-in text is saved as nothing, so the listing uses the Global template.
        $builtIn = $this->check($stats + ['template_html' => str_replace("\n", "\r\n", ListingSettingsRepo::defaultStatsTemplate()) . "\r\n"]);
        self::assertSame('global', $builtIn['source']);
        self::assertSame(['unknown_token'], array_column($builtIn['findings'], 'code'));
        self::assertSame('Saving leaves this box empty, because it\'s the same as Luster\'s built-in template, so this listing uses the Global template. This checks that one.', $builtIn['note']);

        // So is the Global text itself.
        self::assertSame(
            'Saving leaves this box empty, because it\'s the same as the Global template, so this listing uses the Global template. This checks that one.',
            $this->check($stats + ['template_html' => ' <p>{stat_apprvoed}</p>'])['note'],
        );

        // With no Global template, the listing uses Luster's own.
        $this->pdo->exec("DELETE FROM lstr_site_settings WHERE setting_key = 'listing_default_stats_template'");
        $alone = $this->check($stats + ['template_html' => ListingSettingsRepo::defaultStatsTemplate()]);
        self::assertSame('built_in', $alone['source']);
        self::assertSame('Saving leaves this box empty, because it\'s the same as Luster\'s built-in template, and the Global one is empty, so this listing uses Luster\'s built-in template. This checks that one.', $alone['note']);

        // A listing that holds the built-in text on purpose keeps it when saved, so it's checked as it is.
        $this->pdo->prepare('UPDATE lstr_fanlisting_settings SET stats_template = ? WHERE fanlisting_id = ?')->execute([ListingSettingsRepo::defaultStatsTemplate(), 1]);
        $kept = $this->check($stats + ['template_html' => ListingSettingsRepo::defaultStatsTemplate()]);
        self::assertSame('box', $kept['source']);
        self::assertSame('', $kept['note']);
    }

    public function testAnEmptyListingBoxIsCheckedAsTheGlobalTemplate(): void
    {
        $this->setting('listing_default_members_template', '{each_member}' . self::TYPO . '{/each_member}');

        $answer = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'members', 'template_html' => '']);

        self::assertSame('global', $answer['source']);
        self::assertSame('This box is empty, so this listing uses the Global template. This checks that one.', $answer['note']);
        self::assertSame('global', $answer['findings'][0]['source']);
        self::assertNull($answer['findings'][0]['start']);
    }

    public function testAListingIsCheckedWithItsOwnFieldsAndCountry(): void
    {
        $this->fields(1, [['name' => 'fave', 'label' => 'Fave', 'type' => 'text', 'required' => 1]]);

        $members = '{each_member}{fan_fave}{/each_member}';
        self::assertSame([], $this->codes(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'members', 'template_html' => $members]));
        self::assertSame(['unknown_token'], $this->codes(['scope' => 'listing', 'listing_id' => '2', 'template_type' => 'members', 'template_html' => $members]));

        // Listing 1 needs its required field and Country; listing 2 asks for no country.
        $this->pdo->prepare('UPDATE lstr_fanlisting_settings SET country_field_enabled = 0 WHERE fanlisting_id = ?')->execute([2]);
        self::assertSame(['needs:country', 'needs:field:fave'], $this->codes(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'join_form', 'template_html' => self::JOIN]));
        self::assertSame([], $this->codes(['scope' => 'listing', 'listing_id' => '2', 'template_type' => 'join_form', 'template_html' => self::JOIN]));
    }

    public function testGlobalTemplatesAreCheckedForEveryListingsFields(): void
    {
        $this->fields(1, [['name' => 'fave', 'label' => 'Fave', 'type' => 'text', 'required' => 1]]);
        $this->fields(2, [['name' => 'color', 'label' => 'Color', 'type' => 'text', 'required' => 0]]);

        $answer = $this->check(['scope' => 'global', 'template_type' => 'join_form', 'template_html' => self::JOIN]);
        self::assertTrue($answer['ok']);
        self::assertSame(['needs:country', 'needs:field:fave'], array_column($answer['findings'], 'code'));

        // A field one listing has works on Global Templates; one none has doesn't.
        self::assertSame(['unknown_token'], $this->codes(['scope' => 'global', 'template_type' => 'members', 'template_html' => '{each_member}{fan_color}{fan_nope}{/each_member}']));

        // New since the Global template was saved.
        $this->setting('listing_default_members_template', '{each_member}' . self::TYPO . '{/each_member}');
        $saved = $this->check(['scope' => 'global', 'template_type' => 'members', 'template_html' => '{each_member}' . self::TYPO . '{/each_member}']);
        self::assertSame(0, $saved['new']);
    }

    public function testCollectiveTemplatesAreCheckedByTheirPreviewType(): void
    {
        self::assertContains('unknown_token', $this->codes(['scope' => 'collective', 'template_type' => 'latest-joined', 'template_html' => '{nope}']));
        self::assertContains('unknown_token', $this->codes(['scope' => 'collective', 'template_type' => 'collective_adopt_form', 'template_html' => '{nope}']));

        $this->setting('owned_template', '{nope}');
        self::assertSame(0, $this->check(['scope' => 'collective', 'template_type' => 'owned', 'template_html' => "{nope}\n"])['new']);
    }

    public function testJoinRulesAreCheckedWhileTheirAddOnIsOn(): void
    {
        $this->pdo->exec('CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY)');
        $this->pdo->exec("INSERT INTO lstr_addons (addon_key) VALUES ('Rules')");
        $this->pdo->exec("CREATE TABLE lstr_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
            gate_label TEXT NOT NULL DEFAULT '', use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
            version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");

        $own = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'rules', 'template_html' => '<p>Be {nice}</p>']);
        self::assertSame('box', $own['source']);
        self::assertSame(['unknown_token'], array_column($own['findings'], 'code'));
        self::assertSame(1, $own['new']);

        // New against the listing's saved rules, and the Global rules' own setting.
        $this->pdo->exec("INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, '<p>Be {nice}</p>')");
        self::assertSame(0, $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'rules', 'template_html' => "<p>Be {nice}</p>
"])['new']);
        $this->setting('rules_global_body', '<p>Be {kind}</p>');
        self::assertSame(0, $this->check(['scope' => 'global', 'template_type' => 'rules', 'template_html' => '<p>Be {kind}</p> '])['new']);

        // An empty box hands on to the Global rules only while every listing has rules.
        $empty = ['scope' => 'listing', 'listing_id' => '2', 'template_type' => 'rules', 'template_html' => ''];
        self::assertNull($this->check($empty)['source']);
        $this->setting('rules_mode', 'every_listing');
        $global = $this->check($empty);
        self::assertSame('global', $global['source']);
        self::assertSame('This box is empty, so this listing shows the Global Join Rules. This checks those.', $global['note']);
        self::assertSame(['unknown_token'], array_column($global['findings'], 'code'));
    }

    public function testJoinRulesAreRefusedWithoutTheirAddOn(): void
    {
        $response = (new TemplateCheckController($this->app))->check($this->post(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'rules', 'template_html' => 'x']), []);
        self::assertSame(400, $response->getStatus());
    }

    public function testAnEmailIsCheckedAsItGoesOut(): void
    {
        $this->emailsTable();

        // A listing's own email: the subject's findings and the body's, each saying which box.
        $own = $this->check(['scope' => 'email', 'email_scope' => '1', 'template_type' => 'join', 'subject' => 'Hi {fan_nmae}', 'template_html' => "Line\r\n{fan_nme}", 'enabled' => '1']);
        self::assertSame('box', $own['source']);
        $boxes = array_map(static fn(array $f): array => [$f['box'], $f['code'], $f['start'], $f['line']], $own['findings']);
        self::assertSame([['subject', 'unknown_token', 3, 1], ['body', 'unknown_token', 5, 2]], $boxes);
        self::assertSame(2, $own['new']);

        // An empty subject hands the whole email on to the Global one.
        $this->email(0, 'join', 'Global {fan_nmae}', 'Body', true);
        $handed = $this->check(['scope' => 'email', 'email_scope' => '1', 'template_type' => 'join', 'subject' => ' ', 'template_html' => 'Unused', 'enabled' => '1']);
        self::assertSame('global', $handed['source']);
        self::assertSame(['subject', 'body'], array_column($handed['findings'], 'box'));
        self::assertSame(['unknown_token', 'email_body_unused'], array_column($handed['findings'], 'code'));
        self::assertSame(['global', 'box'], array_column($handed['findings'], 'source'));

        // Switched off: nothing is sent, so nothing is checked.
        $off = $this->check(['scope' => 'email', 'email_scope' => '1', 'template_type' => 'join', 'subject' => 'Hi {fan_nmae}', 'template_html' => 'x', 'enabled' => '0']);
        self::assertNull($off['source']);
        self::assertSame('This email is switched off, so nothing is sent.', $off['note']);

        // New against what's saved for this scope only.
        $this->email(1, 'join', 'Hi {fan_nmae}', 'Body', true);
        self::assertSame(0, $this->check(['scope' => 'email', 'email_scope' => '1', 'template_type' => 'join', 'subject' => 'Hi {fan_nmae}', 'template_html' => 'Body!', 'enabled' => '1'])['new']);
        self::assertSame(1, $this->check(['scope' => 'email', 'email_scope' => 'global', 'template_type' => 'join', 'subject' => 'Hi {fan_nmee}', 'template_html' => 'Body', 'enabled' => '1'])['new']);

        // Nothing goes out, and the body still has something to say: it isn't sent.
        $nothing = $this->check(['scope' => 'email', 'email_scope' => 'global', 'template_type' => 'affiliate_rejected', 'subject' => '', 'template_html' => 'Sorry', 'enabled' => '1']);
        self::assertNull($nothing['source']);
        self::assertSame(['email_body_unused'], array_column($nothing['findings'], 'code'));
        self::assertSame(['problem' => 0, 'check' => 1, 'tip' => 0], $nothing['counts']);

        // A listing's email handing on to a switched-off Global one.
        $this->email(0, 'approve', 'Approved', 'Body', false);
        $off = $this->check(['scope' => 'email', 'email_scope' => '1', 'template_type' => 'approve', 'subject' => '', 'template_html' => 'Mine', 'enabled' => '1']);
        self::assertNull($off['source']);
        self::assertSame(['email_body_unused'], array_column($off['findings'], 'code'));

        // The Collective page has its own emails.
        $kim = $this->check(['scope' => 'email', 'email_scope' => 'collective', 'template_type' => 'kim_reset', 'subject' => 'Reset', 'template_html' => 'Hi', 'enabled' => '1']);
        self::assertSame(['needs:reset_url'], array_column($kim['findings'], 'code'));
    }

    public function testWhatItRefuses(): void
    {
        $refused = [
            [['scope' => 'everywhere', 'template_type' => 'members', 'template_html' => 'x'], 400],
            [['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'owned', 'template_html' => 'x'], 400],
            [['scope' => 'global', 'template_type' => 'owned', 'template_html' => 'x'], 400],
            [['scope' => 'collective', 'template_type' => 'members', 'template_html' => 'x'], 400],
            [['scope' => 'listing', 'listing_id' => '9', 'template_type' => 'members', 'template_html' => 'x'], 404],
            [['scope' => 'listing', 'template_type' => 'members', 'template_html' => 'x'], 404],
            [['scope' => 'global', 'template_type' => 'members', 'template_html' => str_repeat('x', FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES + 1)], 422],
            [['scope' => 'email', 'email_scope' => 'everywhere', 'template_type' => 'join', 'subject' => 'x', 'template_html' => 'x'], 400],
            [['scope' => 'email', 'email_scope' => '01', 'template_type' => 'join', 'subject' => 'x', 'template_html' => 'x'], 400],
            [['scope' => 'email', 'email_scope' => 'global', 'template_type' => 'kim_reset', 'subject' => 'x', 'template_html' => 'x'], 400],
            [['scope' => 'email', 'email_scope' => 'collective', 'template_type' => 'join', 'subject' => 'x', 'template_html' => 'x'], 400],
            [['scope' => 'email', 'email_scope' => 'global', 'template_type' => 'nope', 'subject' => 'x', 'template_html' => 'x'], 400],
            [['scope' => 'email', 'email_scope' => '9', 'template_type' => 'join', 'subject' => 'x', 'template_html' => 'x'], 404],
            [['scope' => 'email', 'email_scope' => 'global', 'template_type' => 'join', 'subject' => str_repeat('x', FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES + 1), 'template_html' => 'x'], 422],
        ];
        $this->emailsTable();
        foreach ($refused as [$body, $status]) {
            $response = (new TemplateCheckController($this->app))->check($this->post($body), []);
            self::assertSame($status, $response->getStatus(), (string) json_encode(array_map(static fn(string $v): string => substr($v, 0, 40), $body)));
            $answer = (array) json_decode($response->getBody(), true);
            self::assertFalse($answer['ok']);
            self::assertIsString($answer['error']);
        }

        // As long as Luster can save, counted after the browser's \r\n become \n.
        $longest = str_repeat("x\r\n", intdiv(FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES, 2));
        self::assertTrue($this->check(['scope' => 'global', 'template_type' => 'members', 'template_html' => $longest])['ok']);

        // Anything but text is no text.
        $response = (new TemplateCheckController($this->app))->check(
            new Request([], ['scope' => 'global', 'template_type' => 'members', 'template_html' => ['x']], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []),
            [],
        );
        self::assertSame(200, $response->getStatus());
    }

    /**
     * @param array<string, string> $body
     * @return array<string, mixed>
     */
    private function check(array $body): array
    {
        $response = (new TemplateCheckController($this->app))->check($this->post($body), []);
        self::assertSame(200, $response->getStatus(), $response->getBody());
        return (array) json_decode($response->getBody(), true);
    }

    /**
     * The findings' codes, Tips left out.
     *
     * @param array<string, string> $body
     * @return list<string>
     */
    private function codes(array $body): array
    {
        $findings = array_filter($this->check($body)['findings'], static fn(array $f): bool => $f['level'] !== 'tip');
        return array_values(array_column($findings, 'code'));
    }

    /** @param array<string, string> $body */
    private function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
    }

    private function emailsTable(): void
    {
        $this->pdo->exec("CREATE TABLE lstr_email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL,
            UNIQUE (fanlisting_id, type))");
    }

    private function email(int $listingId, string $type, string $subject, string $body, bool $enabled): void
    {
        $this->pdo->prepare('INSERT INTO lstr_email_templates (fanlisting_id, type, enabled, subject, body) VALUES (?, ?, ?, ?, ?)')
            ->execute([$listingId, $type, $enabled ? 1 : 0, $subject, $body]);
    }

    private function setting(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
    }

    /** @param list<array<string, string|int>> $fields */
    private function fields(int $listingId, array $fields): void
    {
        $this->pdo->prepare('UPDATE owned SET additional = ? WHERE listingid = ?')->execute([serialize($fields), $listingId]);
    }

    private static function settingsTableFromInstaller(string $root): string
    {
        $installer = (string) file_get_contents($root . '/install/index.php');
        self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `lstr_fanlisting_settings` \((.*?)\) ENGINE/s', $installer, $table));
        $columns = [];
        foreach (explode("\n", $table[1]) as $line) {
            if (preg_match('/^\s*`(\w+)`\s+(.*)$/', $line, $column) !== 1) {
                continue;
            }
            if ($column[1] === 'fanlisting_id') {
                $columns[] = 'fanlisting_id INTEGER PRIMARY KEY';
                continue;
            }
            $columns[] = $column[1] . (preg_match("/NOT NULL DEFAULT ('[^']*'|-?\\d+)/", $column[2], $default) === 1 ? ' TEXT NOT NULL DEFAULT ' . $default[1] : ' TEXT NULL');
        }
        self::assertContains('country_field_enabled TEXT NOT NULL DEFAULT 1', $columns, 'Country is asked for unless it says otherwise');

        return 'CREATE TABLE lstr_fanlisting_settings (' . implode(', ', $columns) . ')';
    }
}
