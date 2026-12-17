<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\Database;
use Luster\Support\CountryCleanup;
use Luster\Support\CountryCleanupFiles;

/**
 * Clean Up Countries on a real server, for what SQLite can't show:
 *
 * - "UK", "uk" and "UK ", and "Mexico" and "México", are one value to the column's
 *   collation and still apart here, also in a latin1 MyISAM table from an old Enthusiast;
 * - someone who joins after the check, on another connection, isn't changed;
 * - a member another connection has locked stops that table, which is rolled back, and
 *   running it again finishes it;
 * - on a server that cuts long values instead of refusing them, nothing is cut;
 * - a list of 20,000 members is never in memory at once;
 * - the real pages: preview, download, a real backup, Apply.
 */
final class CountryCleanupCheck
{
    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('Clean Up Countries');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $site->logIn();

        $new = self::addListing($report, $site, 'Countries New');
        $pdo = $site->pdo();
        // Enthusiast 3.1.5's own table (mod_setup.php), in the character set of its day.
        $pdo->exec(
            "CREATE TABLE `countries_old` (
                `email` VARCHAR(64) NOT NULL DEFAULT '', `name` VARCHAR(128) NOT NULL DEFAULT '',
                `country` VARCHAR(128) NOT NULL DEFAULT '', `url` VARCHAR(255) DEFAULT NULL,
                `pending` TINYINT(1) NOT NULL DEFAULT 0, `password` VARCHAR(255) NOT NULL DEFAULT '',
                `showemail` TINYINT(1) NOT NULL DEFAULT 1, `showurl` TINYINT(1) NOT NULL DEFAULT 1,
                `added` DATE DEFAULT NULL, PRIMARY KEY (`email`)
            ) ENGINE=MyISAM DEFAULT CHARSET=latin1"
        );
        $old  = self::register($site, 'Countries Old', 'countries_old');
        $work = str_replace('\\', '/', sys_get_temp_dir()) . '/luster-countries-' . bin2hex(random_bytes(4));
        mkdir($work);
        $log = ini_set('error_log', $work . '/errors.log');

        try {
            self::spellings($report, $site, $new, $old, $work);
            self::changesWhileItRuns($report, $site, $new, $old, $work);
            self::aLockedMember($report, $site, $new, $work);
            self::stoppedPartway($report, $site, $new, $old, $work);
            self::nothingIsCut($report, $site, $new, $work);
            self::manyMembers($report, $site, $old, $work);
        } finally {
            ini_set('error_log', (string) $log);
            foreach (glob($work . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($work);
        }
        self::thePages($report, $site, $new);

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    /** @param array{id: int, table: string} $new @param array{id: int, table: string} $old */
    private static function spellings(Report $report, LusterSite $site, array $new, array $old, string $work): void
    {
        $saved = ['UK', 'uk', 'UK ', 'Mexico', 'México', '  '];
        foreach ([$new, $old] as $listing) {
            self::members($site, $listing['table'], $saved);
        }
        $cleanup = self::cleanup($site->luster(), $site, $work);

        foreach ([['a new InnoDB table', $new], ['an old latin1 MyISAM table', $old]] as [$what, $listing]) {
            $found = $cleanup->spellings([$listing['id']]);
            $names = array_column($found['spellings'], 'country');
            sort($names);
            $report->check("{$what}: every spelling is its own line", $found['problems'] === [] && $names === ['Mexico', 'México', 'UK', 'UK ', 'uk'], (string) json_encode($found, JSON_UNESCAPED_UNICODE));

            $result = $cleanup->apply($cleanup->preview([$listing['id']], ['México', 'UK '], 'Canada'));
            $report->check("{$what}: only the chosen ones change", $result['tables'][0]['done'] === 2 && self::countries($site, $listing['table']) === ['UK', 'uk', 'Canada', 'Mexico', 'Canada', '  '],
                (string) json_encode([$result, self::countries($site, $listing['table'])], JSON_UNESCAPED_UNICODE));
        }
    }

    /** @param array{id: int, table: string} $new @param array{id: int, table: string} $old */
    private static function changesWhileItRuns(Report $report, LusterSite $site, array $new, array $old, string $work): void
    {
        foreach ([$new, $old] as $listing) {
            self::members($site, $listing['table'], ['UK', 'UK', 'UK']);
        }
        $site->pdo()->exec('DELETE FROM lstr_pending_updates');
        $add = $site->pdo()->prepare('INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES (?, ?, ?)');
        $add->execute([$new['id'], 'm0@example.com', '{"country":"UK","name":"Ann"}']);
        $add->execute([$new['id'], 'm1@example.com', '{"country":"UK","name":"É"}']);
        $first = (int) $site->value('SELECT MIN(id) FROM lstr_pending_updates');

        // $site->pdo() is another connection than the one that does the work.
        $cleanup = self::cleanup($site->luster(), $site, $work, static function (string $step) use ($site, $new, $old, $first): void {
            if ($step === 'checked') {
                foreach ([$new, $old] as $listing) {
                    $site->pdo()->exec("INSERT INTO `{$listing['table']}` (email, name, country, url, pending, password, showemail, showurl, added) VALUES ('m9@example.com', 'Late', 'UK', '', 0, '', 0, 1, '2024-06-01')");
                    $site->pdo()->exec("UPDATE `{$listing['table']}` SET country = 'Japan' WHERE email = 'm1@example.com'");
                }
            }
            if ($step === 'requests') {
                $site->pdo()->exec("UPDATE lstr_pending_updates SET changes = '{\"country\":\"UK\",\"name\":\"ann\"}' WHERE id = {$first}");
            }
        });
        $result = $cleanup->apply($cleanup->preview([$new['id'], $old['id']], ['UK'], 'United Kingdom'));

        foreach ([['InnoDB', $new], ['MyISAM', $old]] as [$what, $listing]) {
            $report->check("{$what}: a member who joined after the check, and one who changed country, are left alone",
                self::countries($site, $listing['table']) === ['United Kingdom', 'Japan', 'United Kingdom', 'UK'], (string) json_encode([$result, self::countries($site, $listing['table'])]));
        }
        $requests = array_column($site->rows('SELECT changes FROM lstr_pending_updates ORDER BY id'), 'changes');
        $report->check('a request edited meanwhile, only in capitals, is left alone and the other changes',
            $requests === ['{"country":"UK","name":"ann"}', '{"country":"United Kingdom","name":"É"}'] && $result['requests'] === ['listed' => 2, 'done' => 1, 'failed' => 0],
            (string) json_encode([$requests, $result['requests']], JSON_UNESCAPED_UNICODE));
        $site->pdo()->exec('DELETE FROM lstr_pending_updates');
    }

    /** @param array{id: int, table: string} $new */
    private static function aLockedMember(Report $report, LusterSite $site, array $new, string $work): void
    {
        self::members($site, $new['table'], ['UK', 'UK', 'UK']);
        $db = $site->luster();
        $db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $cleanup = self::cleanup($db, $site, $work, static function (string $step) use ($site, $new): void {
            if ($step === 'checked') {
                $site->pdo()->beginTransaction();
                $site->pdo()->query("SELECT email FROM `{$new['table']}` WHERE email = 'm2@example.com' FOR UPDATE")->fetchAll();
            }
        });
        $result = $cleanup->apply($cleanup->preview([$new['id']], ['UK'], 'United Kingdom'));
        $site->pdo()->rollBack();
        $report->check('a member another connection has locked stops that listing, and nothing in it is half done',
            $result['tables'][0]['failed'] && $result['tables'][0]['done'] === 0 && self::countries($site, $new['table']) === ['UK', 'UK', 'UK'], (string) json_encode([$result['tables'], self::countries($site, $new['table'])]));

        $cleanup = self::cleanup($site->luster(), $site, $work);
        $cleanup->apply($cleanup->preview([$new['id']], ['UK'], 'United Kingdom'));
        $report->check('and running it again finishes it', self::countries($site, $new['table']) === ['United Kingdom', 'United Kingdom', 'United Kingdom']);
    }

    /** @param array{id: int, table: string} $new */
    private static function nothingIsCut(Report $report, LusterSite $site, array $new, string $work): void
    {
        $site->pdo()->exec("CREATE TABLE `countries_thin` (email VARCHAR(64) NOT NULL PRIMARY KEY, name VARCHAR(64) NOT NULL DEFAULT '', country VARCHAR(10) NOT NULL DEFAULT '', pending TINYINT NOT NULL DEFAULT 0) ENGINE=MyISAM");
        $site->pdo()->exec("INSERT INTO `countries_thin` (email, country) VALUES ('thin@example.com', 'UK')");
        $thin = self::register($site, 'Countries Thin', 'countries_thin');
        self::members($site, $new['table'], ['UK']);
        $long = '{"country":"UK","bio":"' . str_repeat('x', 65535 - 25) . '"}';
        $site->pdo()->prepare('INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES (?, ?, ?)')->execute([$new['id'], 'm0@example.com', $long]);

        $db = $site->luster();
        $db->pdo()->exec("SET SESSION sql_mode = ''"); // cuts what doesn't fit, with only a warning
        $cleanup = self::cleanup($db, $site, $work);
        $preview = $cleanup->preview([$new['id'], $thin['id']], ['UK'], 'United Kingdom');
        $cleanup->apply($preview);
        $skipped = array_values(array_filter(array_column($preview['tables'], 'skipped')));
        $report->check('a country column too short for the new name is named and left alone',
            count($skipped) === 1 && str_contains($skipped[0], 'too short') && self::countries($site, 'countries_thin') === ['UK'] && self::countries($site, $new['table']) === ['United Kingdom'], (string) json_encode($preview['tables']));
        $report->check('a request with no room for the new name stays whole',
            $preview['long_requests'] === 1 && $site->value('SELECT changes FROM lstr_pending_updates') === $long);
        $site->pdo()->exec('DELETE FROM lstr_pending_updates');
        $site->pdo()->exec("DELETE FROM owned WHERE dbtable = 'countries_thin'");
        $site->pdo()->exec('DROP TABLE `countries_thin`');
    }

    /** @param array{id: int, table: string} $old */
    private static function manyMembers(Report $report, LusterSite $site, array $old, string $work): void
    {
        $site->pdo()->exec("DELETE FROM `{$old['table']}`");
        foreach (range(0, 19) as $batch) {
            $values = array_map(static fn (int $i): string => "('fan" . ($batch * 1000 + $i) . "@example.com', '" . str_repeat('n', 100) . "', 'UK')", range(1, 1000));
            $site->pdo()->exec("INSERT INTO `{$old['table']}` (email, name, country) VALUES " . implode(', ', $values));
        }
        $cleanup = self::cleanup($site->luster(), $site, $work);
        $cleanup->preview([$old['id']], ['UK'], 'Canada'); // everything loaded once
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $before  = memory_get_usage();
        $preview = $cleanup->preview([$old['id']], ['UK'], 'United Kingdom');
        $used    = memory_get_peak_usage() - $before;
        $start   = microtime(true);
        $result  = $cleanup->apply($preview);
        $took    = microtime(true) - $start;
        if (function_exists('memory_reset_peak_usage')) {
            $report->check('a list of 20,000 members stays out of memory', $preview['members'] === 20000 && $used < 1024 * 1024, number_format($used) . ' bytes');
        }
        $report->check('and all 20,000 change', $result['tables'][0]['done'] === 20000
            && (int) $site->value("SELECT COUNT(*) FROM `{$old['table']}` WHERE country = 'United Kingdom'") === 20000, (string) json_encode($result['tables']));
        $report->note(sprintf('changing 20,000 members took %.1f seconds', $took));
        $site->pdo()->exec("DELETE FROM `{$old['table']}`");
    }

    /**
     * A failure on the fourth member: InnoDB takes the batch back, MyISAM keeps three, and the
     * number given is what's really there.
     *
     * @param array{id: int, table: string} $new @param array{id: int, table: string} $old
     */
    private static function stoppedPartway(Report $report, LusterSite $site, array $new, array $old, string $work): void
    {
        foreach ([['InnoDB', $new, 0], ['MyISAM', $old, 3]] as [$what, $listing, $stays]) {
            self::members($site, $listing['table'], array_fill(0, 7, 'UK'));
            $site->pdo()->exec(
                "CREATE TRIGGER countries_stop BEFORE UPDATE ON `{$listing['table']}` FOR EACH ROW
                 BEGIN IF OLD.email = 'm3@example.com' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stopped'; END IF; END"
            );
            $cleanup = self::cleanup($site->luster(), $site, $work);
            $table   = $cleanup->apply($cleanup->preview([$listing['id']], ['UK'], 'United Kingdom'))['tables'][0];
            $site->pdo()->exec('DROP TRIGGER countries_stop');
            $there = count(array_keys(self::countries($site, $listing['table']), 'United Kingdom', true));
            $report->check("{$what}: after a failure partway, the number changed is what's really there",
                $table['failed'] && !$table['unsure'] && $table['done'] === $stays && $there === $stays, (string) json_encode([$table, $there]));
        }
    }

    /** The hidden code that says which preview a page is showing. */
    private static function revision(string $body): string
    {
        return preg_match('/name="preview" value="([0-9a-f]{32})"/', $body, $found) === 1 ? $found[1] : '';
    }

    /** @param array{id: int, table: string} $new */
    private static function thePages(Report $report, LusterSite $site, array $new): void
    {
        self::members($site, $new['table'], ['UK', 'U.K.', 'Canada']);
        $at   = '/public/admin/members/countries';
        $page = $site->browser->get($at);
        $report->check('the page lists the spellings', $page->status === 200 && $page->contains('value="' . bin2hex('U.K.') . '"'), $page->excerpt(600));

        $page = $site->browser->post($at . '/preview', ['listings' => [$new['id']], 'sources' => [bin2hex('UK'), bin2hex('U.K.')], 'target' => 'United Kingdom']);
        $report->check('Preview shows what would change', $page->status === 200 && $page->contains('>2 members</strong>') && self::countries($site, $new['table']) === ['UK', 'U.K.', 'Canada'], $page->excerpt(600));

        $shown  = ['preview' => self::revision($page->body)];
        $first  = $site->browser->get($at . '/download?' . http_build_query($shown));
        $second = $site->browser->get($at . '/download?' . http_build_query($shown));
        $report->check('Download List sends it, twice', $first->status === 200 && str_contains($first->body, '"m1@example.com"') && $first->body === $second->body, substr($first->body, 0, 300));

        $page = $site->browser->post($at . '/apply', ['preview' => str_repeat('0', 32)]);
        $report->check('Apply from a page showing an older preview changes nothing', $page->contains('That page was showing an older preview') && self::countries($site, $new['table']) === ['UK', 'U.K.', 'Canada'], $page->excerpt(600));

        $page = $site->browser->post($at . '/apply', $shown);
        $report->check('Apply asks for a backup first', $page->contains('Back up first') && self::countries($site, $new['table']) === ['UK', 'U.K.', 'Canada'], $page->excerpt(600));

        $zip = $site->browser->post($at . '/backup');
        $report->check('Download Backup sends a ZIP', $zip->status === 200 && str_starts_with($zip->body, 'PK'), substr($zip->body, 0, 100));

        $page = $site->browser->post($at . '/apply', $shown);
        $report->check('then Apply changes them', $page->status === 200 && $page->contains('What Changed') && self::countries($site, $new['table']) === ['United Kingdom', 'United Kingdom', 'Canada'], $page->excerpt(600));
        $report->check('and nothing about the members is kept', glob($site->root . '/storage/cache/country_cleanup_*') === []);
        $report->check('the Activity Log has one line', (int) $site->value("SELECT COUNT(*) FROM lstr_activity_log WHERE action = 'members.clean_countries'") === 1);
    }

    /** @param (\Closure(string): void)|null $onStep */
    private static function cleanup(Database $db, LusterSite $site, string $work, ?\Closure $onStep = null): CountryCleanup
    {
        return new CountryCleanup($db, $site->config(), new CountryCleanupFiles($work), $onStep);
    }

    /** Empties a member table and fills it: m0, m1 and so on, one for each country. @param list<string> $countries */
    private static function members(LusterSite $site, string $table, array $countries): void
    {
        $site->pdo()->exec("DELETE FROM `{$table}`");
        $add = $site->pdo()->prepare(
            "INSERT INTO `{$table}` (email, name, country, url, pending, password, showemail, showurl, added) VALUES (?, 'Fan', ?, '', 0, '', 0, 1, '2024-06-01')"
        );
        foreach ($countries as $i => $country) {
            $add->execute(["m{$i}@example.com", $country]);
        }
    }

    /** @return list<string> */
    private static function countries(LusterSite $site, string $table): array
    {
        return array_column($site->rows("SELECT country FROM `{$table}` ORDER BY email"), 'country');
    }

    /** @return array{id: int, table: string} */
    private static function register(LusterSite $site, string $subject, string $table): array
    {
        $site->pdo()->prepare(
            "INSERT INTO owned (dbtable, title, subject, email, url, status, opened, additional) VALUES (?, ?, ?, 'owner@example.com', 'https://example.com/', 2, '2010-01-01', '')"
        )->execute([$table, $subject, $subject]);

        return ['id' => (int) $site->pdo()->lastInsertId(), 'table' => $table];
    }

    /** @return array{id: int, table: string} */
    private static function addListing(Report $report, LusterSite $site, string $subject): array
    {
        $site->browser->get('/public/admin/listings/add');
        $page = $site->browser->post('/public/admin/listings/add', [
            'subject' => $subject, 'title' => $subject, 'url' => 'https://example.com/countries/', 'email' => 'owner@example.com',
            'status'  => 'current', 'listing_type' => 'listing', 'opened' => '2024-03-05',
        ]);
        $rows = $site->rows('SELECT listingid, dbtable FROM owned WHERE subject = :subject', ['subject' => $subject]);
        if (!$report->check('Add Listing saves the listing to clean up', count($rows) === 1, $page->excerpt())) {
            throw new \RuntimeException('Nothing after this can run without the listing.');
        }

        return ['id' => (int) $rows[0]['listingid'], 'table' => (string) $rows[0]['dbtable']];
    }
}
