<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\Database;
use Luster\Repositories\ListingRepo;
use Luster\Support\TemplateCheck\TemplateCheckRevision;

/**
 * Check All Templates on a real server: Migration 125's two tables, made the same by
 * the installer and by the migration page; a listing added to a MyISAM `owned` (which
 * can't roll back) while the bump after it fails, which must still leave the saved
 * report stale; "This is on purpose" marks sent twice, taken back, and deleted with
 * their listing (ListingController::purgeListingData() can't run on SQLite); and a
 * report bigger than a TEXT column holds, saved and read back.
 */
final class TemplateReportCheck
{
    private const TYPO = '<p>{stat_apprvoed}</p>';

    /** The bump's own statement (TemplateCheckRevision::bump()). */
    private const BUMP = 'UPDATE lstr_site_settings SET setting_value = COALESCE(';

    private const TABLES = ['lstr_template_check_report', 'lstr_template_check_dismissals'];

    /** Each table's columns: name => [type, nullable, default, extra]. */
    private const COLUMNS = [
        'lstr_template_check_report' => [
            'id'       => ['tinyint unsigned', 'NO', null, ''],
            'revision' => ['bigint unsigned', 'NO', null, ''],
            'catalog'  => ['int unsigned', 'NO', null, ''],
            'version'  => ['varchar(40)', 'NO', null, ''],
            'built_at' => ['int unsigned', 'NO', null, ''],
            'report'   => ['mediumtext', 'NO', null, ''],
            'results'  => ['mediumtext', 'NO', null, ''],
        ],
        'lstr_template_check_dismissals' => [
            'id'            => ['int unsigned', 'NO', null, 'auto_increment'],
            'scope'         => ['varchar(20)', 'NO', null, ''],
            'listing_id'    => ['int unsigned', 'NO', '0', ''],
            'template_type' => ['varchar(100)', 'NO', null, ''],
            'signature'     => ['char(64)', 'NO', null, ''],
            'created_at'    => ['int unsigned', 'NO', null, ''],
        ],
    ];

    /** Each table's keys, the primary key among them: name => [non-unique, columns]. */
    private const KEYS = [
        'lstr_template_check_report'     => ['PRIMARY' => [0, ['id']]],
        'lstr_template_check_dismissals' => [
            'PRIMARY'               => [0, ['id']],
            'uniq_lstr_tcd_finding' => [0, ['scope', 'listing_id', 'template_type', 'signature']],
        ],
    ];

    public static function run(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $report->section('Check All Templates on a real database');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $site->logIn();

        self::checkTables($report, $site);
        self::checkTheMigrationMakesTheSame($report, $site);
        $listings = self::checkAListingAddedToMyIsam($report, $server, $site);
        self::checkMarks($report, $site, $listings);
        self::checkABigReport($report, $site);

        FreshInstallCheck::checkNothingWasLogged($report, $site);
        $site->stopWebServer();
    }

    private static function checkTables(Report $report, LusterSite $site): void
    {
        $shape = self::shape($site);
        foreach (self::COLUMNS as $table => $columns) {
            $report->check($table . ': the installer makes it with the planned columns', ($shape[$table]['columns'] ?? null) === $columns,
                (string) json_encode($shape[$table]['columns'] ?? null));
            $report->check($table . ': InnoDB and utf8mb4_unicode_ci', ($shape[$table]['table'] ?? null) === ['InnoDB', 'utf8mb4_unicode_ci'],
                (string) json_encode($shape[$table]['table'] ?? null));
            // The dismissals' unique key is what lets a finding be marked only once per template.
            $report->check($table . ': the planned primary and unique keys', ($shape[$table]['keys'] ?? null) === self::KEYS[$table],
                (string) json_encode($shape[$table]['keys'] ?? null));
        }
        $report->check('the installer starts the revision at 0', self::revision($site) === '0', var_export(self::revision($site), true));
    }

    /** An update makes the same tables and the same starting revision as a fresh install. */
    private static function checkTheMigrationMakesTheSame(Report $report, LusterSite $site): void
    {
        $before = self::shape($site);
        $pdo    = $site->pdo();
        foreach (self::TABLES as $table) {
            $pdo->exec('DROP TABLE `' . $table . '`');
        }
        $pdo->prepare('DELETE FROM lstr_site_settings WHERE setting_key = ?')->execute([TemplateCheckRevision::KEY]);
        $pdo->prepare('DELETE FROM lstr_migrations WHERE migration_number = ?')->execute([125]);

        $run = $site->runMigrations();
        $report->check('Migration 125 runs on its own with no errors', $run['applied'] >= 1 && $run['errors'] === [],
            "applied {$run['applied']}, errors: " . implode(' | ', $run['errors']));
        $report->check('Migration 125 makes the same tables as the installer', self::shape($site) === $before, (string) json_encode(self::shape($site)));
        $report->check('Migration 125 starts the revision at 0', self::revision($site) === '0', var_export(self::revision($site), true));
        $report->check('Migration 125 is recorded', (int) $site->value('SELECT COUNT(*) FROM lstr_migrations WHERE migration_number = ?', [125]) === 1);
    }

    /**
     * A listing added while the bump after it fails: the bump before it already made the
     * saved report stale, so the next view lists the new listing as a user of the broken
     * Global template nobody used before. A bump before it that fails adds nothing.
     *
     * @return array{moon: int, sun: int}
     */
    private static function checkAListingAddedToMyIsam(Report $report, DatabaseServer $server, LusterSite $site): array
    {
        $pdo = $site->pdo();
        $pdo->exec('ALTER TABLE owned ENGINE=MyISAM');
        $report->check('owned is MyISAM here, as on an old Enthusiast install',
            $site->value('SELECT ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', ['owned']) === 'MyISAM');

        // Moon has its own Statistics template, so the broken Global one is used by nobody.
        $pdo->prepare("INSERT INTO owned (title, subject, dbtable, email, url, status, opened, additional) VALUES (?, ?, '', 'owner@example.com', ?, 2, '2010-01-01', '')")
            ->execute(['Moon', 'Moon', 'https://example.com/moon/']);
        $moon = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES (?, ?)')->execute([$moon, '<p>{stat_approved}</p>']);
        $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute(['listing_default_stats_template', self::TYPO]);
        // Written here without Luster's writers, so the revision moves on as theirs would.
        TemplateCheckRevision::bump($site->luster());

        $page = $site->browser->get('/public/admin/templates/check-all');
        $report->check('the report lists the broken Global template as not used, and nothing to fix',
            $page->contains('Nothing to fix in the templates and emails in use.') && $page->contains('Not used right now'), $page->excerpt());
        $saved = (string) $site->value('SELECT revision FROM lstr_template_check_report WHERE id = ?', [1]);
        $report->check('the report is saved at the revision it read', $saved !== '' && $saved === self::revision($site), $saved . ' / ' . var_export(self::revision($site), true));

        [$db, $hooked] = self::hookedConnection($server, $site);
        $listings      = new ListingRepo($db, $site->config());
        $failOn        = 2;
        $bumps         = 0;
        // What reached the server, in order: each bump, the listing's own write, the bump that failed.
        $steps         = [];
        $hooked->beforeStatement = static function (string $sql) use (&$bumps, &$failOn, &$steps): void {
            if (str_starts_with(ltrim($sql), self::BUMP)) {
                if (++$bumps === $failOn) {
                    $steps[] = 'failed bump';
                    throw new \PDOException('the bump fails here (a check)');
                }
                $steps[] = 'bump';
            } elseif (str_starts_with(ltrim($sql), 'INSERT INTO owned')) {
                $steps[] = 'listing';
            }
        };

        $revision = (int) self::revision($site);
        $log      = $site->root . '/../template-report-check.log';
        $previous = ini_set('error_log', $log);
        try {
            $sun = $listings->insert('Sun', 'Sun', 'https://example.com/sun/', 'owner@example.com', 2, null, null, '2010-01-01');
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
        $report->check('the listing is added although the bump after it fails',
            $site->value('SELECT title FROM owned WHERE listingid = ?', [$sun]) === 'Sun');
        $report->check('a bump came before the listing was written, and the one after it failed',
            $steps === ['bump', 'listing', 'failed bump'], implode(', ', $steps));
        $report->check('the bump before it moved the revision on', (int) self::revision($site) === $revision + 1, var_export(self::revision($site), true));
        $report->check('the failed bump after it is logged',
            is_file($log) && str_contains((string) file_get_contents($log), 'the bump after a write failed'));

        $dashboard = $site->browser->get('/public/admin');
        $report->check('the next Dashboard says a template has a problem', $dashboard->contains('Fix 1 problem in your templates'), $dashboard->excerpt());
        $page = $site->browser->get('/public/admin/templates/check-all');
        $report->check('the report lists the new listing as the broken Global template\'s user',
            self::problems($page) === '1' && $page->contains('Used by 1 listing: Sun'), $page->excerpt());

        $count   = (int) $site->value('SELECT COUNT(*) FROM owned');
        $bumps   = 0;
        $failOn  = 1;
        $steps   = [];
        $refused = false;
        try {
            $listings->insert('Star', 'Star', 'https://example.com/star/', 'owner@example.com', 2, null, null, '2010-01-01');
        } catch (\PDOException) {
            $refused = true;
        }
        $report->check('a bump that fails before a listing is added adds no listing',
            $refused && $steps === ['failed bump'] && (int) $site->value('SELECT COUNT(*) FROM owned') === $count
                && (int) self::revision($site) === $revision + 1, implode(', ', $steps));

        return ['moon' => $moon, 'sun' => $sun];
    }

    /**
     * "This is on purpose" through the real endpoint, sent twice and taken back, and the
     * marks of a deleted listing deleted with it, nobody else's.
     *
     * @param array{moon: int, sun: int} $listings
     */
    private static function checkMarks(Report $report, LusterSite $site, array $listings): void
    {
        $found = json_decode((string) $site->value('SELECT report FROM lstr_template_check_report WHERE id = ?', [1]), true);
        $group = is_array($found) ? ($found['groups'][0] ?? null) : null;
        if (!$report->check('the saved report has the Global template\'s finding', is_array($group) && ($group['key'] ?? '') === 'listing_default_stats_template',
            (string) json_encode($group))) {
            return;
        }
        $mark = [
            'scope'      => (string) $group['scope'],
            'listing_id' => '0',
            'key'        => (string) $group['key'],
            'signature'  => (string) $group['findings'][0]['signature'],
        ];

        $site->browser->get('/public/admin/templates/check-all');
        $first  = $site->browser->post('/public/admin/templates/check/dismiss', $mark);
        $second = $site->browser->post('/public/admin/templates/check/dismiss', $mark);
        $report->check('marking a finding twice keeps one mark', $first->contains('"ok":true') && $second->contains('"ok":true')
            && (int) $site->value('SELECT COUNT(*) FROM lstr_template_check_dismissals') === 1, $first->excerpt() . ' | ' . $second->excerpt());
        $dashboard = $site->browser->get('/public/admin');
        $report->check('a marked finding leaves the Dashboard', !$dashboard->contains('Fix 1 problem in your templates'), $dashboard->excerpt());

        $site->browser->get('/public/admin/templates/check-all');
        $undo = $site->browser->post('/public/admin/templates/check/dismiss', $mark + ['undo' => '1']);
        $dashboard = $site->browser->get('/public/admin');
        $report->check('Undo brings it back', $undo->contains('"ok":true') && $dashboard->contains('Fix 1 problem in your templates')
            && (int) $site->value('SELECT COUNT(*) FROM lstr_template_check_dismissals') === 0, $dashboard->excerpt());

        // Deleting Sun the way the owner does: its own marks go, Moon's and the Global one stay.
        $insert = $site->pdo()->prepare('INSERT INTO lstr_template_check_dismissals (scope, listing_id, template_type, signature, created_at) VALUES (?, ?, ?, ?, ?)');
        foreach ([
            ['listing', $listings['sun'], 'stats_template'],
            ['email', $listings['sun'], 'approve'],
            ['listing', $listings['moon'], 'stats_template'],
            ['email', $listings['moon'], 'approve'],
            ['global', 0, 'listing_default_stats_template'],
        ] as [$scope, $listing, $type]) {
            $insert->execute([$scope, $listing, $type, str_repeat('a', 64), time()]);
        }
        $site->browser->get('/public/admin/listings');
        $deleted = $site->browser->post('/public/admin/listings/' . $listings['sun'] . '/delete');
        $left    = $site->rows('SELECT scope, listing_id FROM lstr_template_check_dismissals ORDER BY id');
        $report->check('deleting a listing deletes its marks, and nobody else\'s', $deleted->contains('deleted successfully')
            && array_map(static fn(array $row): string => $row['scope'] . ':' . (int) $row['listing_id'], $left)
                === ['listing:' . $listings['moon'], 'email:' . $listings['moon'], 'global:0'], (string) json_encode($left) . ' | ' . $deleted->excerpt());
        $site->pdo()->exec('DELETE FROM lstr_template_check_dismissals');
    }

    /** More than a TEXT column holds (64 KB), saved and read back as it was. */
    private static function checkABigReport(Report $report, LusterSite $site): void
    {
        $pdo = $site->pdo();
        foreach (['Comet', 'Nova', 'Pulsar'] as $n => $title) {
            $pdo->prepare("INSERT INTO owned (title, subject, dbtable, email, url, status, opened, additional) VALUES (?, ?, '', 'owner@example.com', ?, 2, '2010-01-01', '')")
                ->execute([$title, $title, 'https://example.com/' . strtolower($title) . '/']);
            $id    = (int) $pdo->lastInsertId();
            $typos = '';
            for ($i = 0; $i < 150; $i++) {
                $typos .= '<p>{stat_typo_' . $n . '_' . $i . '}</p>' . "\n";
            }
            $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES (?, ?)')->execute([$id, $typos]);
        }
        TemplateCheckRevision::bump($site->luster());

        $first  = $site->browser->get('/public/admin/templates/check-all');
        $saved  = $site->rows('SELECT built_at, LENGTH(report) AS size, revision FROM lstr_template_check_report WHERE id = ?', [1])[0] ?? [];
        $report->check('a report bigger than 64 KB is saved', (int) ($saved['size'] ?? 0) > 65535 && (string) ($saved['revision'] ?? '') === self::revision($site),
            (string) json_encode($saved));
        $second = $site->browser->get('/public/admin/templates/check-all');
        $again  = $site->rows('SELECT built_at, LENGTH(report) AS size FROM lstr_template_check_report WHERE id = ?', [1])[0] ?? [];
        $report->check('the next view reads it back as it was, without building it again',
            self::problems($first) !== '' && self::problems($first) === self::problems($second) && ($again['built_at'] ?? null) === ($saved['built_at'] ?? null),
            self::problems($first) . ' / ' . self::problems($second) . ' | ' . (string) json_encode($again));
    }

    /**
     * Each table's engine and collation, columns and keys, in the forms MySQL and MariaDB
     * both give (MySQL 8 leaves out integer display widths).
     *
     * @return array<string, array{table: list<string>, columns: array<string, array{0: string, 1: string, 2: ?string, 3: string}>, keys: array<string, array{0: int, 1: list<string>}>}>
     */
    private static function shape(LusterSite $site): array
    {
        $shape = [];
        foreach (self::TABLES as $table) {
            $info    = $site->rows('SELECT ENGINE, TABLE_COLLATION FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])[0] ?? [];
            $columns = [];
            foreach ($site->rows('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]) as $column) {
                $type    = (string) preg_replace('/^(tinyint|smallint|int|bigint)\(\d+\)/', '$1', strtolower((string) $column['COLUMN_TYPE']));
                $default = $column['COLUMN_DEFAULT'] === null || strtoupper((string) $column['COLUMN_DEFAULT']) === 'NULL' ? null : trim((string) $column['COLUMN_DEFAULT'], "'");
                $columns[(string) $column['COLUMN_NAME']] = [$type, (string) $column['IS_NULLABLE'], $default, strtolower(trim((string) $column['EXTRA']))];
            }
            $keys = [];
            foreach ($site->rows('SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table]) as $key) {
                $keys[(string) $key['INDEX_NAME']][0]   = (int) $key['NON_UNIQUE'];
                $keys[(string) $key['INDEX_NAME']][1][] = (string) $key['COLUMN_NAME'];
            }
            ksort($keys);
            $shape[$table] = ['table' => [(string) ($info['ENGINE'] ?? ''), (string) ($info['TABLE_COLLATION'] ?? '')], 'columns' => $columns, 'keys' => $keys];
        }

        return $shape;
    }

    /** The number on the Check All Templates page's Problems tile, or '' when there's none. */
    private static function problems(Page $page): string
    {
        return preg_match('~<span class="tca-num">(\d+)</span>\s*<span class="tca-tile-label">Problems?<~', $page->body, $m) === 1 ? $m[1] : '';
    }

    private static function revision(LusterSite $site): string|false
    {
        $value = $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?', [TemplateCheckRevision::KEY]);

        return $value === false ? false : (string) $value;
    }

    /** @return array{0: Database, 1: HookedPdo} */
    private static function hookedConnection(DatabaseServer $server, LusterSite $site): array
    {
        /** @var HookedPdo $hooked */
        $hooked = $server->connect($site->database, HookedPdo::class);
        $db     = new Database($site->config());
        $pdo    = new \ReflectionProperty(Database::class, 'pdo');
        $pdo->setAccessible(true);
        $pdo->setValue($db, $hooked);

        return [$db, $hooked];
    }
}
