<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Support\AdminSearch;

/**
 * The admin Search on a real server: %, _, ! and \ typed in a search match only
 * themselves in all four kinds, with the server's own sql_mode and again with
 * NO_BACKSLASH_ESCAPES added (Support\AdminSearch::contains() escapes with "!", which
 * means the same in both); an exact email finds the member, a near one doesn't; and the
 * real page answers.
 */
final class AdminSearchCheck
{
    private const NAMES = ['100% Fans', '1000 Fans', 'fan_art', 'fanXart', 'Bang!', 'Bangs', 'back\\slash', 'backslash'];

    /** What each search must find, and only that. */
    private const ONLY = ['100%' => '100% Fans', 'n_a' => 'fan_art', 'g!' => 'Bang!', 'k\\s' => 'back\\slash'];

    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('Admin Search: what is typed matches only itself');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $site->logIn();

        $table = self::addListing($report, $site);
        $pdo   = $site->pdo();
        foreach (self::NAMES as $i => $name) {
            $pdo->prepare(
                "INSERT INTO owned (dbtable, title, subject, email, url, status, opened, additional)
                 VALUES ('', 'Plain', ?, 'owner@example.com', 'https://example.com/', 2, '2024-01-01', '')"
            )->execute([$name]);
            $pdo->prepare(
                "INSERT INTO `{$table}` (email, name, country, url, pending, password, showemail, showurl, added)
                 VALUES (?, ?, 'Japan', '', 0, '', 0, 1, '2024-06-01')"
            )->execute(["w{$i}@example.com", $name]);
            $pdo->prepare("INSERT INTO lstr_affiliates (name, url, status) VALUES (?, 'https://a.example.com/', 'approved')")->execute([$name]);
            $pdo->prepare("INSERT INTO lstr_joined (name, url) VALUES (?, 'https://j.example.com/')")->execute([$name]);
        }
        $pdo->prepare(
            "INSERT INTO `{$table}` (email, name, country, url, pending, password, showemail, showurl, added)
             VALUES ('prefix.target@example.com', 'Near', 'Japan', '', 0, '', 0, 1, '2024-06-01'),
                    ('target@example.com', 'Target', 'Japan', '', 1, '', 0, 1, '2024-06-01')"
        )->execute();

        foreach (['as the server is set' => '', 'with NO_BACKSLASH_ESCAPES' => 'NO_BACKSLASH_ESCAPES'] as $label => $mode) {
            $db = $site->luster();
            if ($mode !== '') {
                $db->pdo()->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',{$mode}')");
                $now = (string) $db->pdo()->query('SELECT @@SESSION.sql_mode')->fetchColumn();
                $report->check('the search connection has NO_BACKSLASH_ESCAPES', str_contains($now, $mode), $now);
            }
            $search = new AdminSearch($db, $site->config());
            foreach (self::ONLY as $q => $only) {
                $r     = $search->run($q);
                $found = [
                    'listings'   => array_column($r['groups']['listings']['items'], 'subject'),
                    'members'    => array_column($r['groups']['members']['items'], 'name'),
                    'affiliates' => array_column($r['groups']['affiliates']['items'], 'name'),
                    'joined'     => array_column($r['groups']['joined']['items'], 'name'),
                ];
                $report->check("{$label}: \"{$q}\" finds only \"{$only}\" in every kind",
                    $found === array_fill_keys(array_keys($found), [$only]), (string) json_encode($found));
            }
            $members = $search->run('target@example.com')['groups']['members'];
            $report->check("{$label}: an exact email finds that member, never prefix.target@",
                array_column($members['items'], 'email') === ['target@example.com'] && ($members['items'][0]['status'] ?? '') === 'pending',
                (string) json_encode($members['items']));
        }

        // A member table without its status column fails at the count, so it takes no page's places.
        $pdo->exec("CREATE TABLE `search_broken` (email VARCHAR(255) NOT NULL PRIMARY KEY, name VARCHAR(255) NOT NULL DEFAULT '') ENGINE=InnoDB");
        $pdo->exec("INSERT INTO `search_broken` (email, name) VALUES ('broken@example.com', 'Target Too')");
        $pdo->exec(
            "INSERT INTO owned (dbtable, title, subject, email, url, status, opened, additional)
             VALUES ('search_broken', 'A Broken One', 'A Broken One', 'owner@example.com', 'https://example.com/', 2, '2024-01-01', '')"
        );
        $errors  = ini_set('error_log', sys_get_temp_dir() . '/luster-search-check.log');
        $members = (new AdminSearch($site->luster(), $site->config()))->run('target')['groups']['members'];
        ini_set('error_log', (string) $errors);
        $report->check('a member table that can\'t be read is named and left out of the count',
            $members['problems'] === ["Couldn't search A Broken One's members."] && $members['total'] === 1
            && array_column($members['items'], 'email') === ['target@example.com'],
            (string) json_encode($members));
        $pdo->exec("DELETE FROM owned WHERE dbtable = 'search_broken'");
        $pdo->exec('DROP TABLE `search_broken`');

        $page = $site->browser->get('/public/admin/search?q=' . rawurlencode('100%'));
        $report->check('the Search page answers and shows the match', $page->status === 200 && $page->contains('100% Fans') && !$page->contains('1000 Fans'), $page->excerpt(600));

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    /** @return string The listing's member table. */
    private static function addListing(Report $report, LusterSite $site): string
    {
        $site->browser->get('/public/admin/listings/add');
        $page = $site->browser->post('/public/admin/listings/add', [
            'subject'      => 'Search Members',
            'title'        => 'Search Members',
            'url'          => 'https://example.com/search/',
            'email'        => 'owner@example.com',
            'status'       => 'current',
            'listing_type' => 'listing',
            'opened'       => '2024-03-05',
        ]);

        $table = (string) $site->value('SELECT dbtable FROM owned WHERE subject = :subject', ['subject' => 'Search Members']);
        if (!$report->check('Add Listing saves the listing to search', $table !== '', $page->excerpt())) {
            throw new \RuntimeException('Nothing after this can run without the listing.');
        }

        return $table;
    }
}
