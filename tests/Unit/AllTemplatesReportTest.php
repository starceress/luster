<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\TemplateCheckController;
use Luster\Controllers\Admin\TemplateReportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Version;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\MemberTableClaims;
use Luster\Support\TemplateCheck\AllTemplatesReport;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateCheckDismissals;
use Luster\Support\TemplateCheck\TemplateCheckRevision;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Check All Templates: every template and email in use, grouped by where its text lives,
 * saved, and built again only when something it read may have changed. No rebuild saves
 * what an import may have half written or what a failed read missed, and findings marked
 * "on purpose" drop out.
 */
final class AllTemplatesReportTest extends TestCase
{
    private const TYPO = '<p>{stat_apprvoed}</p>';
    private const JOIN = "{field_name}\n{field_email}\n{captcha_block}\n{submit_button}";

    private TracingPdo $pdo;
    private Application $app;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        defined('LUSTER_BASE') || define('LUSTER_BASE', $root);

        $cfgPath = (string) tempnam(sys_get_temp_dir(), 'lstr_all_templates_');
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => '', 'site_name' => 'Test', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application($root, $cfgPath);
        unlink($cfgPath);

        $this->pdo = TracingPdo::memory();
        $this->pdo->upsertKey = 'fanlisting_id';
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        foreach ([
            "CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
                dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
                category_id INTEGER NULL, opened TEXT NULL)",
            self::settingsTableFromInstaller($root),
            'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)',
            'CREATE TABLE lstr_migrations (migration_number INTEGER PRIMARY KEY)',
            'CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, installed_at TEXT NULL)',
            "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
                gate_label TEXT NOT NULL DEFAULT '', use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
                version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)",
            "CREATE TABLE lstr_email_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL, UNIQUE (fanlisting_id, type))",
            'CREATE TABLE lstr_template_check_report (id INTEGER PRIMARY KEY, revision INTEGER NOT NULL, catalog INTEGER NOT NULL,
                version TEXT NOT NULL, built_at INTEGER NOT NULL, report TEXT NOT NULL, results TEXT NOT NULL)',
            'CREATE TABLE lstr_template_check_dismissals (id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL, listing_id INTEGER NOT NULL DEFAULT 0,
                template_type TEXT NOT NULL, signature TEXT NOT NULL, created_at INTEGER NOT NULL, UNIQUE (scope, listing_id, template_type, signature))',
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->setting(TemplateCheckRevision::KEY, '0');
        for ($n = 1; $n <= Version::LATEST_MIGRATION; $n++) {
            $this->pdo->quietWith('INSERT INTO lstr_migrations (migration_number) VALUES (?)', [$n]);
        }
        foreach ([1 => 'Moon FL', 2 => 'Star FL'] as $id => $title) {
            $this->pdo->quietWith('INSERT INTO owned (listingid, title, url, subject, dbtable) VALUES (?, ?, ?, ?, ?)', [$id, $title, 'https://fans.test/', 'Moon', 'fl_' . $id]);
            $this->pdo->quietWith('INSERT INTO lstr_fanlisting_settings (fanlisting_id) VALUES (?)', [$id]);
        }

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
    // What's listed
    // -----------------------------------------------------------------------

    public function testAGlobalTemplateTwoListingsUseIsListedOnceWithThem(): void
    {
        $this->setting('listing_default_stats_template', self::TYPO);
        $report = $this->report();

        self::assertSame([[AllTemplatesReport::GLOBAL, 'listing_default_stats_template']], self::where($report));
        self::assertSame([1, 2], $report['groups'][0]['users']);
        self::assertSame(['unknown_token'], array_column($report['groups'][0]['findings'], 'code'));
        self::assertArrayNotHasKey('listings', $report['groups'][0]['findings'][0], 'Both listings get it');
        self::assertSame(1, AllTemplatesReport::problems($report));
    }

    public function testAGlobalTemplateEveryListingReplacedNeverCounts(): void
    {
        $this->setting('listing_default_stats_template', self::TYPO);
        $this->listingSetting('stats_template', '<p>{stat_approved}</p>', 1);
        $this->listingSetting('stats_template', '<p>{stat_approved}</p>', 2);
        $report = $this->report();

        self::assertSame([[AllTemplatesReport::UNUSED, 'listing_default_stats_template']], self::where($report));
        self::assertSame(0, AllTemplatesReport::problems($report));
    }

    public function testAFindingOnlySomeOfItsListingsGetNamesThem(): void
    {
        // Listing 2's Join form doesn't ask for a country, so only listing 1's needs the box.
        $this->setting('listing_default_join_form_template', self::JOIN);
        $this->listingSetting('country_field_enabled', '0', 2);
        $report = $this->report();

        self::assertSame([1, 2], $report['groups'][0]['users']);
        self::assertSame([[1]], array_column($report['groups'][0]['findings'], 'listings'));
    }

    public function testAListingsOwnTemplateAndEmailsAreItsOwn(): void
    {
        $this->listingSetting('stats_template', self::TYPO, 2);
        $this->email(2, 'join', 'Hi {fan_nmae}', 'Welcome!');
        $this->email(0, 'approve', 'Approved', 'Hi {fan_nmee}');
        // A listing's email with no subject hands on: what's wrong there is the Global one's.
        $this->email(1, 'approve', '', 'Unused');
        $report = $this->report();

        self::assertSame([
            [AllTemplatesReport::LISTING, 'stats_template', TemplateCheckDismissals::LISTING, 2],
            [AllTemplatesReport::GLOBAL, 'approve', TemplateCheckDismissals::GLOBAL_EMAIL, 0],
            [AllTemplatesReport::LISTING, 'approve', TemplateCheckDismissals::EMAIL, 1],
            [AllTemplatesReport::LISTING, 'join', TemplateCheckDismissals::EMAIL, 2],
        ], array_map(static fn(array $g): array => [$g['where'], $g['key'], $g['scope'], $g['listing_id']], $report['groups']));
        self::assertSame(['email_body_unused'], array_column($report['groups'][2]['findings'], 'code'), 'Only the listing\'s own email');
        self::assertTrue($report['groups'][3]['findings'][0]['subject']);
    }

    public function testAListingsTemplatesAreReadTheWayThePagesReadThem(): void
    {
        // Enthusiast's $$fan_name$$ is read as {fan_name}, which Statistics doesn't fill.
        $this->listingSetting('stats_template', '<p>$$fan_name$$</p>', 1);
        // An old built-in Members template counts as nothing saved.
        $this->listingSetting('members_template', '<div class="fl-member-list">' . "\n" . '{each_member}' . "\n" . '<div class="fl-member-item">'
            . "\n" . '  {if_fan_url}<a class="fl-member-name" href="{fan_url}" rel="noopener noreferrer">{fan_name}</a>{/if_fan_url}{if_no_fan_url}<span class="fl-member-name">{fan_name}</span>{/if_no_fan_url}'
            . "\n" . '  {if_fan_country}<span class="fl-member-country">{fan_country}</span>{/if_fan_country}'
            . "\n" . '</div>' . "\n" . '{/each_member}' . "\n" . '</div>{fan_nmae}', 2);
        $report = $this->report();

        self::assertSame([[AllTemplatesReport::LISTING, 'stats_template'], [AllTemplatesReport::LISTING, 'members_template']], self::where($report));
        self::assertSame(['{fan_name}'], array_column($report['groups'][0]['findings'], 'text'));

        // The old one written with Enthusiast's tokens is still the old one: the listing takes
        // the Global Members template, and what's wrong there.
        $this->listingSetting('members_template', '<div class="fl-member-list">' . "\n" . '{each_member}' . "\n" . '<div class="fl-member-item">'
            . "\n" . '  {if_fan_url}<a class="fl-member-name" href="{fan_url}" rel="noopener noreferrer">$$fan_name$$</a>{/if_fan_url}{if_no_fan_url}<span class="fl-member-name">$$fan_name$$</span>{/if_no_fan_url}'
            . "\n" . '  {if_fan_country}<span class="fl-member-country">{fan_country}</span>{/if_fan_country}'
            . "\n" . '</div>' . "\n" . '{/each_member}' . "\n" . '</div>', 2);
        $this->setting('listing_default_members_template', '{each_member}<p>{fan_nmae}</p>{/each_member}');
        TemplateCheckRevision::bump($this->app->getDatabase());
        $report = $this->report();
        self::assertSame([[AllTemplatesReport::LISTING, 'stats_template'], [AllTemplatesReport::GLOBAL, 'listing_default_members_template']], self::where($report));
        self::assertSame([1, 2], $report['groups'][1]['users']);
        self::assertSame(['{fan_nmae}'], array_column($report['groups'][1]['findings'], 'text'));
    }

    public function testJoinRulesAreTheOnesThePagesShow(): void
    {
        $this->pdo->quietWith('INSERT INTO lstr_addons (addon_key) VALUES (?)', ['Rules']);
        $this->setting('rules_global_body', '<p>{not_a_rules_token}</p>');

        // Each listing chooses, and neither has: nobody gets the Global rules.
        $this->setting('rules_mode', 'per_listing');
        self::assertSame([[AllTemplatesReport::UNUSED, 'rules_body']], self::where($this->report()));
        self::assertSame(0, AllTemplatesReport::problems($this->report()));

        // Every listing has rules: both get them.
        $this->settingAgain('rules_mode', 'every_listing');
        $report = $this->report();
        self::assertSame([[AllTemplatesReport::GLOBAL, 'rules_body']], self::where($report));
        self::assertSame([1, 2], $report['groups'][0]['users']);

        // Listing 1's own rules, then the rules switched off everywhere.
        $this->pdo->quietWith('INSERT INTO lstr_rules (fanlisting_id, body, enabled, use_global) VALUES (?, ?, ?, ?)', [1, '<p>Be {nice}</p>', 1, 0]);
        TemplateCheckRevision::bump($this->app->getDatabase());
        $report = $this->report();
        self::assertSame(
            [[AllTemplatesReport::LISTING, 'rules_body', 1], [AllTemplatesReport::GLOBAL, 'rules_body', 0]],
            array_map(static fn(array $g): array => [$g['where'], $g['key'], $g['listing_id']], $report['groups']),
        );
        self::assertSame([2], $report['groups'][1]['users']);
        $this->settingAgain('rules_mode', 'off');
        self::assertSame([[AllTemplatesReport::UNUSED, 'rules_body']], self::where($this->report()));
    }

    public function testACollectiveFormOfSpacesIsCheckedAsItsPageDrawsIt(): void
    {
        $this->setting('collective_contact_form_template', "  \n");
        $report = $this->report();
        self::assertSame([[AllTemplatesReport::COLLECTIVE, 'collective_contact_form_template']], self::where($report));
        self::assertGreaterThan(0, AllTemplatesReport::problems($report));
    }

    public function testAnAddOnsTemplatesOnlyCountWhileItsOn(): void
    {
        $this->setting('kim_reset_form_template', '<p>{nope}</p>');
        $this->email(EmailTemplateRepo::COLLECTIVE_ID, 'kim_reset', 'Reset', 'Hi {nope}');
        $this->listingSetting('newsfeed_template', '<p>{nope}</p>', 1);
        $report = $this->report();
        self::assertSame(
            [[AllTemplatesReport::UNUSED, 'newsfeed_template'], [AllTemplatesReport::UNUSED, 'kim_reset_form_template'], [AllTemplatesReport::UNUSED, 'kim_reset']],
            self::where($report),
        );
        self::assertSame(0, AllTemplatesReport::problems($report));

        $this->pdo->quietWith('INSERT INTO lstr_addons (addon_key) VALUES (?), (?)', ['Kim', 'Newsfeed']);
        TemplateCheckRevision::bump($this->app->getDatabase());
        self::assertSame(
            [[AllTemplatesReport::LISTING, 'newsfeed_template'], [AllTemplatesReport::COLLECTIVE, 'kim_reset_form_template'], [AllTemplatesReport::COLLECTIVE, 'kim_reset']],
            self::where($this->report()),
        );
    }

    // -----------------------------------------------------------------------
    // When it's built again
    // -----------------------------------------------------------------------

    public function testAFreshReportIsntBuiltAgain(): void
    {
        $this->setting('listing_default_stats_template', self::TYPO);
        $first = $this->report();
        $this->pdo->statements = [];

        self::assertSame($first, $this->report());
        self::assertSame([], $this->pdo->statementsMatching('/FROM lstr_fanlisting_settings/'), 'Nothing is read again');
    }

    public function testAChangeMakesItStale(): void
    {
        self::assertSame([], $this->report()['groups']);
        (new ListingSettingsRepo($this->app->getDatabase()))->saveSuccessTemplate(1, '{if_joined_pending}{fan_nmae}{/if_joined_pending}');
        self::assertSame([[AllTemplatesReport::LISTING, 'success_template']], self::where($this->report()));
    }

    public function testAnotherLusterOrCheckerOrAWeekBuildsItAgain(): void
    {
        foreach ([
            'version'  => 'older',
            'catalog'  => TemplateCatalog::VERSION - 1,
            'built_at' => time() - AllTemplatesReport::MAX_AGE - 1,
        ] as $column => $stale) {
            $this->report();
            $this->pdo->quietWith('UPDATE lstr_template_check_report SET ' . $column . ' = ?', [$stale]);
            $this->pdo->statements = [];
            $this->report();
            self::assertNotSame([], $this->pdo->statementsMatching('/FROM lstr_fanlisting_settings/'), $column);
        }
    }

    public function testWhatAnotherCheckerOrLusterSavedIsCheckedAgainInItsWords(): void
    {
        $this->setting('listing_default_stats_template', self::TYPO);
        // A listing's email with no subject: its text isn't sent (email_body_unused).
        $this->email(1, 'approve', '', 'Unused');
        $fresh = $this->report();
        $words = static fn(array $report): array => array_merge(...array_map(
            static fn(array $g): array => array_column($g['findings'], 'message'),
            $report['groups'],
        ));
        self::assertCount(2, $words($fresh));

        foreach (['catalog' => TemplateCatalog::VERSION - 1, 'version' => 'older'] as $column => $other) {
            // As an update finds it: the report and every result saved in the old words.
            $report  = json_decode((string) $this->pdo->query('SELECT report FROM lstr_template_check_report')->fetchColumn(), true);
            $results = json_decode((string) $this->pdo->query('SELECT results FROM lstr_template_check_report')->fetchColumn(), true);
            foreach ($report['groups'] as $g => $group) {
                foreach ($group['findings'] as $i => $finding) {
                    $report['groups'][$g]['findings'][$i]['message'] = 'Old words';
                }
            }
            foreach ($results as $key => $findings) {
                foreach ($findings as $i => $finding) {
                    $results[$key][$i]['message'] = 'Old words';
                }
            }
            $this->pdo->quietWith('UPDATE lstr_template_check_report SET report = ?, results = ?, ' . $column . ' = ?', [
                json_encode($report), json_encode($results), $other,
            ]);

            self::assertSame($words($fresh), $words($this->report()), $column);
        }
    }

    public function testARebuildReusesWhatDidntChange(): void
    {
        $this->setting('listing_default_stats_template', self::TYPO);
        $this->report();

        // A saved result is used as it is: its wording, changed here, comes back unchanged.
        $results = json_decode((string) $this->pdo->query('SELECT results FROM lstr_template_check_report')->fetchColumn(), true);
        foreach ($results as $key => $findings) {
            foreach ($findings as $i => $finding) {
                $results[$key][$i]['message'] = 'Kept: ' . $finding['message'];
            }
        }
        $this->pdo->quietWith('UPDATE lstr_template_check_report SET results = ?', [json_encode($results)]);

        TemplateCheckRevision::bump($this->app->getDatabase());
        self::assertStringStartsWith('Kept: ', $this->report()['groups'][0]['findings'][0]['message']);

        // What changed is checked again.
        $this->settingAgain('listing_default_stats_template', '<p>{stat_membres}</p>');
        self::assertStringStartsWith('Fix or take out {stat_membres}.', $this->report()['groups'][0]['findings'][0]['message']);
    }

    public function testAnEditDuringARebuildLeavesItStale(): void
    {
        $this->report();
        TemplateCheckRevision::bump($this->app->getDatabase());

        // Between the rebuild's reads, an admin saves a broken template.
        $db   = $this->app->getDatabase();
        $done = false;
        $this->pdo->beforeStatement = static function (string $sql) use (&$done, $db): void {
            if (!$done && str_contains($sql, 'FROM lstr_email_templates')) {
                $done = true;
                (new ListingSettingsRepo($db))->saveSuccessTemplate(2, '{if_joined_pending}{fan_nmae}{/if_joined_pending}');
            }
        };
        $this->report();
        $this->pdo->beforeStatement = null;

        self::assertSame([[AllTemplatesReport::LISTING, 'success_template']], self::where($this->report()), 'The next view shows it');
    }

    public function testAReadThatFailsSavesNothing(): void
    {
        $this->setting('listing_default_stats_template', self::TYPO);
        $failed = false;
        $this->pdo->beforeStatement = static function (string $sql) use (&$failed): void {
            if (!$failed && str_starts_with($sql, 'SELECT setting_key, setting_value FROM lstr_site_settings')) {
                $failed = true;
                throw new \PDOException('the read failed');
            }
        };
        try {
            $this->report();
            self::fail('The read failed');
        } catch (\PDOException) {
        }
        $this->pdo->beforeStatement = null;

        self::assertFalse($this->pdo->query('SELECT COUNT(*) FROM lstr_template_check_report')->fetchColumn() > 0, 'Nothing saved');
        self::assertSame(1, AllTemplatesReport::problems($this->report()), 'The next view reads it all');

        // The page says what happened.
        $this->pdo->beforeStatement = static function (string $sql): void {
            if (str_starts_with($sql, 'SELECT setting_key, setting_value FROM lstr_site_settings')) {
                throw new \PDOException('the read failed');
            }
        };
        TemplateCheckRevision::bump($this->app->getDatabase());
        $log = (string) tempnam(sys_get_temp_dir(), 'lstr_report_log_');
        $was = ini_set('error_log', $log);
        try {
            self::assertStringContainsString('couldn&rsquo;t read your templates just now', $this->page());

            // The listings' names too.
            $this->pdo->beforeStatement = static function (string $sql): void {
                if (str_starts_with($sql, 'SELECT * FROM owned')) {
                    throw new \PDOException('the read failed');
                }
            };
            self::assertStringContainsString('couldn&rsquo;t read your templates just now', $this->page());
        } finally {
            ini_set('error_log', $was === false ? '' : $was);
            unlink($log);
        }
    }

    public function testBeforeItsMigrationEachViewBuildsItAndNothingIsLogged(): void
    {
        // New code on a site whose migrations haven't run yet: no table to save the report in.
        $this->pdo->quiet('DROP TABLE lstr_template_check_report');
        $this->setting('listing_default_stats_template', self::TYPO);
        $log = (string) tempnam(sys_get_temp_dir(), 'lstr_report_log_');
        $was = ini_set('error_log', $log);
        try {
            self::assertSame(1, AllTemplatesReport::problems($this->report()));
            self::assertSame(1, AllTemplatesReport::problems($this->report()));
            self::assertSame('', (string) file_get_contents($log), 'Nothing logged');
        } finally {
            ini_set('error_log', $was === false ? '' : $was);
            unlink($log);
        }
    }

    public function testASaveThatFailsIsLogged(): void
    {
        $this->setting('listing_default_stats_template', self::TYPO);
        $this->pdo->beforeStatement = static function (string $sql): void {
            if (str_starts_with($sql, 'UPDATE lstr_template_check_report')) {
                throw new \PDOException('the save failed');
            }
        };
        $log = (string) tempnam(sys_get_temp_dir(), 'lstr_report_log_');
        $was = ini_set('error_log', $log);
        try {
            self::assertSame(1, AllTemplatesReport::problems($this->report()), 'The view still has its report');
            self::assertStringContainsString('Saving the template check report failed: the save failed', (string) file_get_contents($log));
        } finally {
            $this->pdo->beforeStatement = null;
            ini_set('error_log', $was === false ? '' : $was);
            unlink($log);
        }
    }

    // -----------------------------------------------------------------------
    // Imports
    // -----------------------------------------------------------------------

    public function testARebuildWhileAnImportRunsIsntSaved(): void
    {
        $this->pdo->locksHeld = [$this->importLock()];
        $this->setting('listing_default_stats_template', self::TYPO);
        self::assertSame(1, AllTemplatesReport::problems($this->report()), 'Shown');
        self::assertFalse($this->pdo->query('SELECT COUNT(*) FROM lstr_template_check_report')->fetchColumn() > 0, 'Not saved');
    }

    public function testAnImportThatEndsDuringARebuildStillLeavesItUnsaved(): void
    {
        // The rebuild finds the import running; the import writes another template and dies
        // before its last bump, letting go of its lock; the rebuild ends with the lock free.
        $this->pdo->locksHeld = [$this->importLock()];
        $pdo  = $this->pdo;
        $done = false;
        $pdo->beforeStatement = static function (string $sql) use (&$done, $pdo): void {
            if (!$done && str_contains($sql, 'FROM lstr_email_templates')) {
                $done = true;
                $pdo->quietWith('UPDATE lstr_fanlisting_settings SET stats_template = ? WHERE fanlisting_id = ?', [self::TYPO, 1]);
                $pdo->locksHeld = [];
            }
        };
        $this->report();
        $pdo->beforeStatement = null;

        self::assertFalse($this->pdo->query('SELECT COUNT(*) FROM lstr_template_check_report')->fetchColumn() > 0, 'Nothing saved');
        self::assertSame([[AllTemplatesReport::LISTING, 'stats_template']], self::where($this->report()), 'The next view reads it all again');
    }

    /** @return iterable<string, array{0: bool}> */
    public static function importEndings(): iterable
    {
        yield 'it finishes' => [false];
        yield 'it fails right after' => [true];
    }

    #[DataProvider('importEndings')]
    public function testAnImportOfABrokenTemplateShowsOnTheNextView(bool $fails): void
    {
        self::assertSame(0, AllTemplatesReport::problems($this->report()));
        $pdo = $this->pdo;
        try {
            TemplateCheckRevision::duringImport($this->app->getDatabase(), static function () use ($pdo, $fails): void {
                $pdo->quietWith('UPDATE lstr_fanlisting_settings SET stats_template = ? WHERE fanlisting_id = ?', [self::TYPO, 2]);
                if ($fails) {
                    throw new \RuntimeException('the import failed');
                }
            });
        } catch (\RuntimeException) {
        }
        self::assertSame(1, AllTemplatesReport::problems($this->report()));
    }

    // -----------------------------------------------------------------------
    // "This is on purpose"
    // -----------------------------------------------------------------------

    public function testAMarkSurvivesAnEditElsewhereButNotANewMistake(): void
    {
        $this->listingSetting('stats_template', self::TYPO, 1);
        $finding    = $this->report()['groups'][0]['findings'][0];
        $dismissals = new TemplateCheckDismissals($this->app->getDatabase());
        $dismissals->dismiss(TemplateCheckDismissals::LISTING, 1, 'stats_template', $finding['signature']);
        self::assertSame([], $this->shown()['groups']);

        $repo = new ListingSettingsRepo($this->app->getDatabase());
        $repo->saveTemplateColumnStrict(1, 'stats_template', "<h1>Stats</h1>\n" . self::TYPO);
        self::assertSame([], $this->shown()['groups'], 'An edit elsewhere');

        $repo->saveTemplateColumnStrict(1, 'stats_template', self::TYPO . '<p>{stat_membres}</p>');
        self::assertSame(['{stat_membres}'], array_column($this->shown()['groups'][0]['findings'], 'text'), 'A new mistake still shows');

        // Marked in another template, it still shows here.
        $dismissals->undo(TemplateCheckDismissals::LISTING, 1, 'stats_template', $finding['signature']);
        $dismissals->dismiss(TemplateCheckDismissals::LISTING, 2, 'stats_template', $finding['signature']);
        self::assertSame(2, count($this->shown()['groups'][0]['findings']));
    }

    public function testThePanelMarksAndUnmarks(): void
    {
        $answer = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'stats', 'template_html' => self::TYPO]);
        self::assertSame(['scope' => 'listing', 'listing_id' => 1, 'key' => 'stats_template'], $answer['mark']);
        $signature = $answer['findings'][0]['signature'];
        self::assertSame(hash('sha256', "unknown_token\n{stat_apprvoed}"), $signature);
        self::assertFalse($answer['findings'][0]['dismissed']);
        self::assertSame(1, $answer['counts']['problem']);

        $mark = ['scope' => 'listing', 'listing_id' => '1', 'key' => 'stats_template', 'signature' => $signature];
        self::assertSame(200, $this->dismiss($mark)->getStatus());
        self::assertSame(200, $this->dismiss($mark)->getStatus(), 'Marking it again changes nothing');
        $marked = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'stats', 'template_html' => self::TYPO]);
        self::assertTrue($marked['findings'][0]['dismissed']);
        self::assertSame(0, $marked['counts']['problem']);
        self::assertSame(1, $marked['dismissed']);

        // Not new either: only the other mistake is.
        $both = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'stats', 'template_html' => self::TYPO . '<p>{stat_membres}</p>']);
        self::assertSame(1, $both['new']);

        self::assertSame(200, $this->dismiss($mark + ['undo' => '1'])->getStatus());
        self::assertFalse($this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'stats', 'template_html' => self::TYPO])['findings'][0]['dismissed']);

        foreach ([
            [['listing_id' => '1', 'key' => 'stats_template', 'scope' => 'everywhere'] + $mark, 400],
            [['key' => 'owned_template'] + $mark, 400],
            [['signature' => 'nope'] + $mark, 400],
            [['listing_id' => '-1'] + $mark, 400],
            [['listing_id' => '0'] + $mark, 400],
            [['scope' => 'global', 'listing_id' => '1', 'key' => 'listing_default_stats_template'] + $mark, 400],
            [['listing_id' => '9'] + $mark, 404],
        ] as [$body, $status]) {
            self::assertSame($status, $this->dismiss($body)->getStatus(), (string) json_encode($body));
        }
        self::assertSame(200, $this->dismiss(['scope' => 'global', 'listing_id' => '0', 'key' => 'listing_default_stats_template'] + $mark)->getStatus());
        self::assertSame(200, $this->dismiss(['scope' => 'collective_email', 'listing_id' => '0', 'key' => 'kim_reset'] + $mark)->getStatus());
    }

    public function testBeforeItsMigrationMarkingSaysTheUpdateIsNeeded(): void
    {
        // New code on a site whose migrations haven't run yet: the panel offers the button, but there's no table.
        $this->pdo->quiet('DROP TABLE lstr_template_check_dismissals');
        self::assertFalse($this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'stats', 'template_html' => self::TYPO])['findings'][0]['dismissed']);

        $mark = ['scope' => 'listing', 'listing_id' => '1', 'key' => 'stats_template', 'signature' => hash('sha256', "unknown_token\n{stat_apprvoed}")];
        foreach ([$mark, $mark + ['undo' => '1']] as $body) {
            $response = $this->dismiss($body);
            self::assertSame(409, $response->getStatus());
            self::assertSame(
                'Run the migration page (Luster needs Migration 125), then try again: a finding can\'t be marked before that database update.',
                json_decode($response->getBody(), true)['error'] ?? null,
            );
        }
    }

    public function testAListingsBoxShowsTheGlobalTemplatesMarks(): void
    {
        // Marked in the Global template, it's marked in every box that hands on to it.
        $this->setting('listing_default_stats_template', self::TYPO);
        (new TemplateCheckDismissals($this->app->getDatabase()))->dismiss(TemplateCheckDismissals::GLOBAL, 0, 'listing_default_stats_template', hash('sha256', "unknown_token\n{stat_apprvoed}"));
        $handed = $this->check(['scope' => 'listing', 'listing_id' => '1', 'template_type' => 'stats', 'template_html' => '']);
        self::assertTrue($handed['findings'][0]['dismissed']);
        self::assertSame(['scope' => 'global', 'listing_id' => 0, 'key' => 'listing_default_stats_template'], $handed['findings'][0]['mark']);
        self::assertSame(0, $handed['counts']['problem']);
        self::assertSame([], $this->shown()['groups']);

        // An email that hands on to the Global one, the same way.
        $this->email(0, 'approve', 'Approved {fan_nmae}', 'Body');
        (new TemplateCheckDismissals($this->app->getDatabase()))->dismiss(TemplateCheckDismissals::GLOBAL_EMAIL, 0, 'approve', hash('sha256', "unknown_token\n{fan_nmae}"));
        $email  = $this->check(['scope' => 'email', 'email_scope' => '1', 'template_type' => 'approve', 'subject' => '', 'template_html' => 'Mine', 'enabled' => '1']);
        $global = array_values(array_filter($email['findings'], static fn(array $f): bool => $f['source'] === 'global'));
        self::assertTrue($global[0]['dismissed']);
        self::assertSame('global_email', $global[0]['mark']['scope']);
    }

    // -----------------------------------------------------------------------
    // The page
    // -----------------------------------------------------------------------

    public function testThePageListsEachTemplateWithItsBox(): void
    {
        $this->setting('listing_default_stats_template', self::TYPO);
        $this->listingSetting('reset_form_template', '<p>{nope}</p>', 2);
        $this->email(2, 'join', 'Hi {fan_nmae}', 'Welcome!');

        $page = $this->page();
        self::assertStringContainsString('Used by 2 listings: Moon FL, Star FL', $page);
        self::assertStringContainsString('href="https://luster.test/admin/listings/global-templates?check=listing_default_stats_template"', $page);
        self::assertStringContainsString('href="https://luster.test/admin/listings/2/edit?check=reset_form_template#tab-templates"', $page);
        self::assertStringContainsString('href="https://luster.test/admin/emails?tab=templates&amp;listing=2&amp;check=et-body-join"', $page);
        self::assertStringContainsString('Join Confirmation', $page);
        self::assertStringContainsString('{stat_apprvoed}', $page);
    }

    // -----------------------------------------------------------------------

    /** @return array{built_at: int, groups: list<array<string, mixed>>} */
    private function report(): array
    {
        return (new AllTemplatesReport($this->app))->current();
    }

    /** @return array{built_at: int, groups: list<array<string, mixed>>} */
    private function shown(): array
    {
        return AllTemplatesReport::withoutDismissed($this->report(), (new TemplateCheckDismissals($this->app->getDatabase()))->all());
    }

    private function page(): string
    {
        return (new TemplateReportController($this->app))
            ->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1']), [])->getBody();
    }

    /**
     * @param array{groups: list<array<string, mixed>>} $report
     * @return list<array{0: string, 1: string}>
     */
    private static function where(array $report): array
    {
        return array_map(static fn(array $group): array => [$group['where'], $group['key']], $report['groups']);
    }

    private function importLock(): string
    {
        return MemberTableClaims::for($this->app->getDatabase(), $this->app->getConfig())->lockName();
    }

    private function setting(string $key, string $value): void
    {
        $this->pdo->quietWith('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)', [$key, $value]);
    }

    /** A setting changed outside Luster's writers: the revision moves on as an edit's would. */
    private function settingAgain(string $key, string $value): void
    {
        $this->pdo->quietWith('UPDATE lstr_site_settings SET setting_value = ? WHERE setting_key = ?', [$value, $key]);
        TemplateCheckRevision::bump($this->app->getDatabase());
    }

    private function listingSetting(string $column, string $value, int $listingId): void
    {
        $this->pdo->quietWith('UPDATE lstr_fanlisting_settings SET ' . $column . ' = ? WHERE fanlisting_id = ?', [$value, $listingId]);
    }

    private function email(int $listingId, string $type, string $subject, string $body): void
    {
        $this->pdo->quietWith('INSERT INTO lstr_email_templates (fanlisting_id, type, subject, body) VALUES (?, ?, ?, ?)', [$listingId, $type, $subject, $body]);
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

    /** @param array<string, string> $body */
    private function dismiss(array $body): Response
    {
        return (new TemplateCheckController($this->app))->dismiss($this->post($body), []);
    }

    /** @param array<string, string> $body */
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
