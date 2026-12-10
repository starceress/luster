<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Rules\Controllers\RulesAdminController;
use Luster\Controllers\Admin\EmailTemplatesController;
use Luster\Controllers\Admin\ListingController;
use Luster\Controllers\Admin\SettingsController;
use Luster\Controllers\Admin\TemplateCheckController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Version;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\TemplateCheck\AfterSave;
use Luster\Support\TemplateCheck\CheckReport;
use Luster\Support\TemplateCheck\EmailReport;
use Luster\Support\TemplateCheck\Finding;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The line a template or email save leaves (AfterSave): which boxes the save changed
 * have a Problem or a Check of their own, each with a link that opens its Check panel,
 * on every page that saves templates or emails. It never stops a save.
 */
final class TemplateCheckAfterSaveTest extends TestCase
{
    private const TYPO = '<p>{fan_nmae}</p>';

    private PDO $pdo;
    private Application $app;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        defined('LUSTER_BASE') || define('LUSTER_BASE', $root);

        $cfgPath = (string) tempnam(sys_get_temp_dir(), 'lstr_after_save_');
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => '', 'site_name' => 'Test', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application($root, $cfgPath);
        unlink($cfgPath);

        $this->pdo = new class ('sqlite::memory:') extends PDO {
            /** MySQL's upsert, in SQLite's words, for the tables saved here. */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $keys = [
                    'lstr_site_settings'       => 'setting_key',
                    'lstr_fanlisting_settings' => 'fanlisting_id',
                    'lstr_email_templates'     => 'fanlisting_id, type',
                    'lstr_rules'               => 'fanlisting_id',
                ];
                if (str_contains($query, 'ON DUPLICATE KEY UPDATE')
                    && preg_match('/INSERT INTO\s+`?(\w+)`?/', $query, $table) === 1
                    && isset($keys[$table[1]])) {
                    $query = (string) preg_replace(
                        '/VALUES\((\w+)\)/',
                        'excluded.$1',
                        str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT (' . $keys[$table[1]] . ') DO UPDATE SET', $query),
                    );
                }

                return parent::prepare($query, $options);
            }
        };
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));

        $this->pdo->exec("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, opened TEXT NULL)");
        $this->pdo->exec(self::settingsTableFromInstaller($root));
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE lstr_migrations (migration_number INTEGER PRIMARY KEY)');
        $this->pdo->exec('CREATE TABLE lstr_template_revisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, template_key TEXT NOT NULL,
            value TEXT NULL, saved_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, saved_by_admin_id INTEGER NULL)');
        $this->pdo->exec('CREATE TABLE lstr_activity_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
            description TEXT NULL, ip_address TEXT NULL, created_at TEXT NULL)');
        $this->pdo->exec("CREATE TABLE lstr_email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL,
            UNIQUE (fanlisting_id, type))");
        $this->pdo->exec('CREATE TABLE lstr_template_check_dismissals (id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL,
            listing_id INTEGER NOT NULL DEFAULT 0, template_type TEXT NOT NULL, signature TEXT NOT NULL, created_at INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, installed_at TEXT NULL)');
        $this->pdo->exec("INSERT INTO lstr_addons (addon_key) VALUES ('Rules')");
        $this->pdo->exec("CREATE TABLE lstr_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
            gate_label TEXT NOT NULL DEFAULT '', use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
            version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)");
        for ($n = 1; $n <= Version::LATEST_MIGRATION; $n++) {
            $this->pdo->exec('INSERT INTO lstr_migrations (migration_number) VALUES (' . $n . ')');
        }
        $this->pdo->exec("INSERT INTO owned (listingid, title, url, email, subject, dbtable) VALUES (1, 'Moon FL', 'https://fans.test/', 'owner@example.com', 'Moon', 'fl_1')");
        $this->pdo->exec('INSERT INTO lstr_fanlisting_settings (fanlisting_id) VALUES (1)');

        $property = new ReflectionProperty(Database::class, 'pdo');
        $property->setAccessible(true);
        $property->setValue($this->app->getDatabase(), $this->pdo);

        $_SESSION = ['lstr_admin_id' => 1];
    }

    protected function tearDown(): void
    {
        unset($_SESSION);
    }

    // -----------------------------------------------------------------------
    // The line
    // -----------------------------------------------------------------------

    public function testOnlyTheBoxesASaveChangesAreChecked(): void
    {
        $old = ['a' => 'same', 'b' => 'before', 'c' => 'gone', 'd' => null];
        $new = ['a' => 'same', 'b' => 'after', 'c' => null, 'd' => 'new', 'e' => ''];
        self::assertSame(['b' => 'after', 'd' => 'new'], AfterSave::changed($old, $new));
    }

    public function testTheLineCountsTheBoxsOwnProblemsAndChecks(): void
    {
        $mine = static fn(string $level): Finding => new Finding($level, 'x', 'Mine.');
        $theirs = (new Finding(Finding::PROBLEM, 'x', 'The Global template has this.'))->from(Finding::IN_GLOBAL);

        $line = AfterSave::line('template', '/admin/listings/1/edit?group=members#tab-templates', [
            ['Members List', 'members_template', new CheckReport(Finding::IN_BOX, '', [$mine(Finding::PROBLEM), $mine(Finding::CHECK), $mine(Finding::CHECK), $mine(Finding::TIP)])],
            ['Join Form', 'join_form_template', new CheckReport(Finding::IN_BOX, '', [$mine(Finding::TIP)])],
            ['Statistics', 'stats_template', new CheckReport(Finding::IN_GLOBAL, 'This box is empty...', [$theirs])],
            ['Codes', 'codes_template', null],
        ]);
        self::assertSame([
            'lead'  => '1 template has something to look at:',
            'items' => [[
                'label'    => 'Members List',
                'box'      => 'members_template',
                'url'      => '/admin/listings/1/edit?group=members&check=members_template#tab-templates',
                'problems' => 1,
                'checks'   => 2,
            ]],
        ], $line);

        // An email counts its subject and its body.
        $email = AfterSave::line('email', '/admin/emails?tab=templates', [
            ['join', 'et-body-join', new EmailReport(Finding::IN_BOX, '', [$mine(Finding::PROBLEM)], [$mine(Finding::CHECK)])],
            ['approve', 'et-body-approve', new EmailReport(Finding::IN_BOX, '', [], [$mine(Finding::PROBLEM)])],
        ]);
        self::assertSame('2 emails have something to look at:', $email['lead'] ?? null);
        self::assertSame([[1, 1], [1, 0]], array_map(static fn(array $item): array => [$item['problems'], $item['checks']], $email['items']));

        self::assertNull(AfterSave::line('template', '/x', [['Join Form', 'join_form_template', new CheckReport(Finding::IN_BOX, '', [$mine(Finding::TIP)])]]));
    }

    public function testEachLinkOpensItsBoxsPanel(): void
    {
        self::assertSame('/a/b?group=x&check=members_template#tab-templates', AfterSave::url('/a/b?group=x#tab-templates', 'members_template'));
        self::assertSame('/admin/rules/global?check=global-rules-body', AfterSave::url('/admin/rules/global', 'global-rules-body'));
        self::assertSame('/a?check=a%20b%26c', AfterSave::url('/a', 'a b&c'));
    }

    public function testACheckThatFailsLeavesNoLineAndTheSaveStands(): void
    {
        $session = $this->app->getSession();
        $session->set(AfterSave::FLASH, ['lead' => 'From an earlier save', 'items' => []]);
        $log = (string) tempnam(sys_get_temp_dir(), 'lstr_after_save_log_');
        $was = ini_set('error_log', $log);
        try {
            AfterSave::remember($session, 'templates', 'template', '/x', static function (): array {
                throw new \RuntimeException('the check broke');
            });
        } finally {
            ini_set('error_log', $was === false ? '' : $was);
        }
        self::assertNull($session->get(AfterSave::FLASH));
        self::assertStringContainsString('Checking the saved templates failed: the check broke', (string) file_get_contents($log));
        unlink($log);
    }

    // -----------------------------------------------------------------------
    // Every page that saves templates or emails
    // -----------------------------------------------------------------------

    public function testAListingsTemplatesTab(): void
    {
        $listings = new ListingController($this->app);
        $listings->saveTemplates($this->post(['members_template' => self::TYPO, 'return_group' => 'members']), ['id' => '1']);
        $line = $this->line();
        self::assertSame('templates', $line['form']);
        self::assertSame('1 template has something to look at:', $line['lead']);
        self::assertSame(['Members List', 'members_template', 'https://luster.test/admin/listings/1/edit?group=members&check=members_template#tab-templates'], $this->first($line));

        // Saved again as it is: nothing changed, so nothing is said.
        $listings->saveTemplates($this->post(['members_template' => self::TYPO, 'return_group' => 'members']), ['id' => '1']);
        self::assertNull($this->line());
    }

    public function testCheckSeesWhatSaveKeeps(): void
    {
        $this->pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('listing_default_stats_template', '<p>{stat_apprvoed}</p>')");
        $builtIn = ListingSettingsRepo::defaultStatsTemplate();

        $check = (new TemplateCheckController($this->app))->check($this->post(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'stats', 'template_html' => $builtIn]), []);
        $answer = (array) json_decode($check->getBody(), true);
        (new ListingController($this->app))->saveTemplates($this->post(['stats_template' => $builtIn]), ['id' => '1']);

        // Save keeps nothing, so the listing shows the Global template: that's what Check checked.
        self::assertNull($this->pdo->query('SELECT stats_template FROM lstr_fanlisting_settings WHERE fanlisting_id = 1')->fetchColumn());
        self::assertSame('global', $answer['source']);
        self::assertSame(['unknown_token'], array_column($answer['findings'], 'code'));
    }

    public function testAFindingMarkedOnPurposeIsLeftOut(): void
    {
        $listings = new ListingController($this->app);
        $marks    = new \Luster\Support\TemplateCheck\TemplateCheckDismissals($this->app->getDatabase());
        $marks->dismiss('listing', 1, 'members_template', hash('sha256', "unknown_token\n{fan_nmae}"));
        $listings->saveTemplates($this->post(['members_template' => '{each_member}' . self::TYPO . '{/each_member}', 'return_group' => 'members']), ['id' => '1']);
        self::assertNull($this->line(), 'Its only finding is marked');

        // The Emails switch too.
        $emails = new EmailTemplatesController($this->app);
        $emails->save($this->post(['scope' => '1', 'email_subject_join' => 'Hi {fan_nmae}', 'email_body_join' => 'Welcome!', 'email_enabled_join' => '0']), []);
        $marks->dismiss('email', 1, 'join', hash('sha256', "unknown_token\n{fan_nmae}"));
        $answer = (array) json_decode($emails->toggleEnabled($this->post(['scope' => '1', 'type' => 'join', 'enabled' => '1']), [])->getBody(), true);
        self::assertSame(['ok' => true, 'check' => null], $answer);
    }

    public function testGlobalTemplates(): void
    {
        (new ListingController($this->app))->saveGlobalTemplates($this->post(['listing_default_members_template' => self::TYPO]), []);
        self::assertSame(
            ['Members List', 'listing_default_members_template', 'https://luster.test/admin/listings/global-templates?check=listing_default_members_template'],
            $this->first($this->line()),
        );
        self::assertSame('global-templates', $this->line()['form'] ?? null);
    }

    public function testCollectiveTemplates(): void
    {
        (new SettingsController($this->app))->updateTemplates($this->post(['owned_template' => '{each_owned}{owned_nmae}{/each_owned}', 'return_group' => 'owned']), []);
        self::assertSame(
            ['Owned Listings', 'owned_template', 'https://luster.test/admin/collective/templates?group=owned&check=owned_template'],
            $this->first($this->line()),
        );
        self::assertSame('collective-templates', $this->line()['form'] ?? null);
    }

    public function testTheEmailsPage(): void
    {
        $emails = new EmailTemplatesController($this->app);
        $send   = ['scope' => '1', 'email_subject_join' => 'Hi {fan_nmae}', 'email_body_join' => 'Welcome!', 'email_enabled_join' => '1'];
        $emails->save($this->post($send), []);
        $line = $this->line();
        self::assertSame('emails', $line['form']);
        self::assertSame('1 email has something to look at:', $line['lead']);
        self::assertSame(['join', 'et-body-join', 'https://luster.test/admin/emails?tab=templates&listing=1&check=et-body-join'], $this->first($line));

        // Switched off, it sends nothing, so there's nothing to look at.
        $emails->save($this->post(['email_enabled_join' => '0'] + $send), []);
        self::assertNull($this->line());

        // Switched back on with the same words, it's checked again.
        $emails->save($this->post($send), []);
        self::assertSame('et-body-join', $this->first($this->line())[1]);

        // The Global emails.
        $emails->save($this->post(['scope' => 'global'] + $send), []);
        self::assertSame(['join', 'et-body-join', 'https://luster.test/admin/emails?tab=templates&check=et-body-join'], $this->first($this->line()));
    }

    public function testTheEmailSwitchOpensThePanelOfAnEmailItTurnsOnWithSomethingToLookAt(): void
    {
        $emails = new EmailTemplatesController($this->app);
        $typo   = ['scope' => '1', 'email_subject_join' => 'Hi {fan_nmae}', 'email_body_join' => 'Welcome!', 'email_enabled_join' => '0'];
        $emails->save($this->post($typo), []);
        $switch = fn(string $on): array => (array) json_decode($emails->toggleEnabled($this->post(['scope' => '1', 'type' => 'join', 'enabled' => $on]), [])->getBody(), true);

        // The answer is the email as saved, whatever the editor holds now: that's what goes out.
        $on = $switch('1');
        self::assertTrue($on['ok']);
        self::assertSame(1, (int) $this->pdo->query("SELECT enabled FROM lstr_email_templates WHERE fanlisting_id = 1 AND type = 'join'")->fetchColumn());
        self::assertSame([['subject', 'unknown_token', '{fan_nmae}']], array_map(static fn(array $f): array => [$f['box'], $f['code'], $f['text']], $on['check']['findings']));
        self::assertSame(['problem' => 1, 'check' => 0, 'tip' => 0], $on['check']['counts']);
        self::assertSame('Switched on, this email goes out as it was last saved, so this checks that. Changes you haven\'t saved aren\'t in it.', $on['check']['note']);
        self::assertSame(['ok' => true, 'check' => null], $switch('0'));

        // A typo in the body, the same way.
        $emails->save($this->post(['email_subject_join' => 'Hi {fan_name}', 'email_body_join' => 'Welcome, {fan_nmae}!'] + $typo), []);
        self::assertSame([['body', 'unknown_token', '{fan_nmae}']], array_map(static fn(array $f): array => [$f['box'], $f['code'], $f['text']], $switch('1')['check']['findings']));
        $switch('0');

        // Nothing to look at: switched on quietly.
        $emails->save($this->post(['email_subject_join' => 'Hi {fan_name}'] + $typo), []);
        self::assertSame(['ok' => true, 'check' => null], $switch('1'));
    }

    public function testJoinRules(): void
    {
        $rules = new RulesAdminController($this->app);
        $rules->editSave($this->post(['body' => '<p>Be {nice}</p>', 'rules_choice' => 'custom', '_redirect_to_listing' => '1']), ['id' => '1']);
        self::assertSame(['Join Rules', 'rules-body', 'https://luster.test/admin/listings/1/edit?tab=rules&check=rules-body'], $this->first($this->line()));
        self::assertSame('rules', $this->line()['form'] ?? null);

        $rules->editSave($this->post(['body' => '<p>Be {kind}</p>', 'rules_choice' => 'custom']), ['id' => '1']);
        self::assertSame(['Join Rules', 'rules-body', 'https://luster.test/admin/rules/1/edit?check=rules-body'], $this->first($this->line()));

        // The same words saved again aren't news; the same words fans start getting are.
        $rules->editSave($this->post(['body' => '<p>Be {kind}</p>', 'rules_choice' => 'custom']), ['id' => '1']);
        self::assertNull($this->line());
        $this->pdo->exec('UPDATE lstr_rules SET use_global = 1 WHERE fanlisting_id = 1');
        $rules->editSave($this->post(['body' => '<p>Be {kind}</p>', 'rules_choice' => 'custom']), ['id' => '1']);
        self::assertSame('rules-body', $this->first($this->line())[1]);
        $this->pdo->exec('UPDATE lstr_rules SET enabled = 0 WHERE fanlisting_id = 1');
        $rules->editSave($this->post(['body' => '<p>Be {kind}</p>', 'rules_choice' => 'custom']), ['id' => '1']);
        self::assertSame('rules-body', $this->first($this->line())[1]);

        $rules->globalSave($this->post(['body' => '<p>Be {nice}</p>']), []);
        self::assertSame(['Join Rules', 'global-rules-body', 'https://luster.test/admin/rules/global?check=global-rules-body'], $this->first($this->line()));
        self::assertSame('global-rules', $this->line()['form'] ?? null);
    }

    public function testThePageShowsTheLineOnce(): void
    {
        $rules = new RulesAdminController($this->app);
        $rules->globalSave($this->post(['body' => '<p>Be {nice}, {kind}</p>']), []);

        $page = $rules->globalForm(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1']), [])->getBody();
        self::assertStringContainsString('1 template has something to look at:', $page);
        self::assertMatchesRegularExpression(
            '#<a href="https://luster\.test/admin/rules/global\?check=global-rules-body" class="link" data-check-open="global-rules-body">Join Rules \(2 problems\)</a>\.#',
            $page,
        );

        $again = $rules->globalForm(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1']), [])->getBody();
        self::assertStringNotContainsString('data-check-open', $again);
    }

    public function testTheEmailsPageNamesItsEmails(): void
    {
        $template_check_flash = AfterSave::line('email', '/admin/emails?tab=templates', [
            ['join', 'et-body-join', new EmailReport(Finding::IN_BOX, '', [new Finding(Finding::PROBLEM, 'x', 'Mine.')], [])],
            ['kim_reset', 'et-body-kim_reset', new EmailReport(Finding::IN_BOX, '', [], [new Finding(Finding::CHECK, 'x', 'Mine.'), new Finding(Finding::CHECK, 'y', 'Mine.')])],
        ]);
        $template_check_labels = ['join' => 'Join <Confirmation>'];
        ob_start();
        include LUSTER_BASE . '/templates/admin/_template-check-flash.php';
        $html = (string) ob_get_clean();

        self::assertStringContainsString('class="callout callout-warn" role="status"', $html);
        self::assertStringContainsString('data-check-open="et-body-join">Join &lt;Confirmation&gt; (1 problem)</a>,', $html);
        self::assertStringContainsString('href="/admin/emails?tab=templates&amp;check=et-body-kim_reset" class="link" data-check-open="et-body-kim_reset">kim_reset (2 checks)</a>.', $html);
    }

    public function testEditListingShowsTheLineAtTheFormThatWasSaved(): void
    {
        $line = AfterSave::line('template', '/x', [['Join Rules', 'rules-body', new CheckReport(Finding::IN_BOX, '', [new Finding(Finding::PROBLEM, 'x', 'Mine.')])]]);
        $shown = static function (string $form, ?string $here) use ($line): bool {
            $template_check_flash = ['form' => $form] + $line;
            $template_check_form  = $here;
            ob_start();
            include LUSTER_BASE . '/templates/admin/_template-check-flash.php';
            return str_contains((string) ob_get_clean(), 'data-check-open="rules-body"');
        };
        self::assertTrue($shown('rules', 'rules'));
        self::assertFalse($shown('rules', 'templates'));
        self::assertTrue($shown('rules', null), 'a page with one form shows any line');

        // Edit Listing has both places, each with its form.
        $page = (string) file_get_contents(LUSTER_BASE . '/templates/admin/listings/edit.php');
        self::assertStringContainsString("\$template_check_form = 'templates';", $page);
        self::assertSame(1, substr_count($page, '_template-check-flash.php'), 'the Join Rules section has its own (rules/edit.php)');
        $rules = (string) file_get_contents(LUSTER_BASE . '/templates/admin/addons/rules/edit.php');
        self::assertStringContainsString("\$template_check_form = (\$_rules_embedded ?? false) ? 'rules' : null;", $rules);
    }

    /** @return array{lead: string, items: list<array<string, mixed>>}|null */
    private function line(): ?array
    {
        $line = $this->app->getSession()->get(AfterSave::FLASH);
        return is_array($line) ? $line : null;
    }

    /**
     * The line's only item: its name, box and link.
     *
     * @param array{lead: string, items: list<array<string, mixed>>}|null $line
     * @return list<mixed>
     */
    private function first(?array $line): array
    {
        self::assertNotNull($line, 'a line was left');
        self::assertCount(1, $line['items']);
        $item = $line['items'][0];
        self::assertGreaterThan(0, $item['problems'] + $item['checks']);
        return [$item['label'], $item['box'], $item['url']];
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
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

        return 'CREATE TABLE lstr_fanlisting_settings (' . implode(', ', $columns) . ')';
    }
}
