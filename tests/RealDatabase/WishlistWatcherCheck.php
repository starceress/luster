<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Addons\Wishlist\WishlistAddon;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\StoredPost;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Support\NetworkUpdates\UpdatePostReader;
use Luster\Support\SettingClaim;
use PDO;

/**
 * Wishlist Watcher, unit W2a: Migration 120's tables, storing network update posts on a
 * real server, and the run lock taken from two connections.
 *
 * - A fresh install has the two network update tables, defined exactly as Migration 120
 *   makes them on an install updated from v1.0.0-6 that had the Wishlist add-on's table;
 *   that update also makes the add-on's two watcher tables, defined exactly as
 *   WishlistAddon::install() makes them, and uninstalling the add-on drops those two
 *   and leaves the network tables.
 * - Posts and mentions are stored, cut to fit and keyed in full (4-byte UTF-8 included),
 *   reconciled when edited, and old ones removed except what a watch match points at.
 * - SettingClaim's "someone else got there first" is MySQL's duplicate key.
 * - The run lock: one connection holds it, a second can't take it or think it holds it,
 *   and it's free again once the first lets go or its connection closes.
 */
final class WishlistWatcherCheck
{
    private const NETWORK_TABLES = ['lstr_network_update_posts', 'lstr_network_update_mentions'];
    private const WATCH_TABLES   = ['lstr_wishlist_watch_matches', 'lstr_wishlist_watch_names'];

    public static function run(Report $report, DatabaseServer $server, LusterSite $main, LusterSite $site): void
    {
        $report->section('Wishlist Watcher: Migration 120, storing posts and the run lock');

        // 1. The tables.
        $fresh = self::definitions($main->pdo(), self::NETWORK_TABLES);
        $report->check('a fresh install makes the two network update tables', !in_array(null, $fresh, true), implode(', ', array_keys(array_filter($fresh, 'is_null'))));

        $site->useCodeFrom('v1.0.0-6');
        $site->startWebServer();
        $site->runInstaller();
        // The Wishlist add-on as v1.0.0-6 made it: only its own table.
        $site->pdo()->exec(
            "CREATE TABLE IF NOT EXISTS `lstr_wishlist` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `subject` VARCHAR(255) NOT NULL DEFAULT '', PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $site->useCurrentCode();
        $site->logIn();
        $run = $site->runMigrations();
        $report->check('the migrations run with no errors', $run['errors'] === [], implode(' | ', $run['errors']));

        $migrated = self::definitions($site->pdo(), [...self::NETWORK_TABLES, ...self::WATCH_TABLES]);
        $report->check(
            'Migration 120 makes the network tables exactly as the installer does',
            array_intersect_key($migrated, $fresh) === $fresh,
            self::differences($fresh, $migrated),
        );

        $clean = $server->connect($server->createDatabase('watchinstall'));
        (new WishlistAddon())->install($clean);
        $installed = self::definitions($clean, self::WATCH_TABLES);
        $report->check(
            "and the add-on's two watcher tables exactly as WishlistAddon::install() does",
            !in_array(null, $installed, true) && array_intersect_key($migrated, $installed) === $installed,
            self::differences($installed, $migrated),
        );

        $clean->exec("CREATE TABLE `lstr_network_update_posts` (`id` INT)");
        (new WishlistAddon())->uninstall($clean);
        $left = $clean->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
        $report->check("uninstalling the add-on drops its tables and leaves Luster's network table", $left === ['lstr_network_update_posts'], implode(', ', $left));

        // 2. Storing posts.
        $repo = new NetworkUpdatesRepo($site->luster());
        $now  = time();
        $long = str_repeat("\u{1F319}", 600);
        $post = new UpdatePost('tfl', 900001, "Movies \u{2013} F/U/C/O \u{1F319}", 'https://thefanlistings.org/updates/?p=900001', $now - 3600, ['Movies', 'Actors'], '<p>one</p>');
        $first = $repo->storePost($post, new PostReading([
            new UpdateMention(UpdateMention::AVAILABLE, $long, 'https://fan.example.org/' . str_repeat('a', 1200), '', 'Closed', null),
            new UpdateMention(UpdateMention::AT_RISK, 'Velvet Comet', '', 'Films', 'Overdue', '2026-12-01'),
        ], []), $now);
        $row = $site->rows('SELECT CHAR_LENGTH(subject) AS s, CHAR_LENGTH(link_url) AS l, mention_key FROM lstr_network_update_mentions WHERE id = ?', [$first->added[0]])[0] ?? [];
        $report->check(
            'a post is stored with its mentions, long text cut to fit (4-byte characters too) and keyed in full',
            $first->outcome === StoredPost::NEW && count($first->added) === 2
                && (int) ($row['s'] ?? 0) === 500 && (int) ($row['l'] ?? 0) === 1000
                && ($row['mention_key'] ?? '') === (new UpdateMention(UpdateMention::AVAILABLE, $long, 'https://fan.example.org/' . str_repeat('a', 1200), '', 'Closed', null))->mentionKey(),
            json_encode($row),
        );
        $report->check(
            'its read hash and categories are kept',
            $site->value('SELECT read_hash FROM lstr_network_update_posts WHERE post_id = 900001') === UpdatePostReader::readHash($post)
                && $site->value('SELECT categories FROM lstr_network_update_posts WHERE post_id = 900001') === '["Movies","Actors"]',
        );

        $again = $repo->storePost($post, new PostReading([], []), $now + 1);
        $report->check('the same post again changes nothing but when it was read', $again->outcome === StoredPost::UNCHANGED && (int) $site->value('SELECT COUNT(*) FROM lstr_network_update_mentions') === 2);

        $edited = new UpdatePost('tfl', 900001, $post->title, $post->url, $post->publishedAt, $post->categories, '<p>two</p>');
        $changed = $repo->storePost($edited, new PostReading([
            new UpdateMention(UpdateMention::AT_RISK, 'Velvet Comet', '', 'Films', 'Overdue', '2026-12-03'),
        ], []), $now + 2);
        $report->check(
            'an edited post keeps the mention still in it (its new date in place) and withdraws the other',
            $changed->outcome === StoredPost::CHANGED && $changed->kept === [$first->added[1]] && $changed->withdrawn === [$first->added[0]]
                && $site->value('SELECT deadline FROM lstr_network_update_mentions WHERE id = ?', [$first->added[1]]) === '2026-12-03'
                && (int) $site->value('SELECT withdrawn_at FROM lstr_network_update_mentions WHERE id = ?', [$first->added[0]]) === $now + 2,
        );

        $repo->saveState('tfl', ['ok_at' => $now, 'error' => "The site couldn\u{2019}t be reached \u{1F319}"]);
        $report->check('a network\'s reading state is saved and read back', $repo->readState('tfl') === ['ok_at' => $now, 'error' => "The site couldn\u{2019}t be reached \u{1F319}"]);

        $big = ['ok_at' => $now, 'unrecognised' => [str_repeat('x', 60000)]];
        $repo->saveState('tafl', $big);
        $refused = false;
        try {
            $repo->saveState('tafl', ['ok_at' => $now, 'unrecognised' => [str_repeat('y', NetworkUpdatesRepo::MAX_SETTING_BYTES)]]);
        } catch (\LengthException) {
            $refused = true;
        }
        $report->check(
            "a 60 KB state fits the setting's TEXT column, and one over 64 KB is refused before writing",
            $refused && $repo->readState('tafl') === $big,
        );

        $old = $repo->storePost(new UpdatePost('tafl', 500001, 'Old', 'https://www.animefanlistings.com/updates/?p=500001', 1000, [], '<p>old</p>'), new PostReading([
            new UpdateMention(UpdateMention::AVAILABLE, 'Kept', '', '', 'Closed', null),
            new UpdateMention(UpdateMention::AVAILABLE, 'Gone', '', '', 'Closed', null),
        ], []), $now);
        $site->pdo()->prepare("INSERT INTO lstr_wishlist_watch_matches (wishlist_id, mention_id, kind, found_at, found_by) VALUES (1, ?, 'name', ?, 'automatic')")
            ->execute([$old->added[0], $now]);
        $removed = $repo->removeOld(2000, [['lstr_wishlist_watch_matches', 'mention_id']]);
        $report->check(
            'old posts go, except a mention a watch match points at (and its post)',
            $removed === 0 && (int) $site->value('SELECT COUNT(*) FROM lstr_network_update_mentions WHERE post_ref = ?', [$old->postRef]) === 1,
            "removed {$removed}",
        );

        // 3. SettingClaim's duplicate key on MySQL.
        $one = $site->luster();
        $two = $site->luster();
        $missing = ['exists' => false, 'value' => null];
        $report->check(
            "a claim on a missing setting: the first wins, the second sees MySQL's duplicate key and loses",
            SettingClaim::take($one, 'wishlist_watch_check_claim', $missing, '1')
                && !SettingClaim::take($two, 'wishlist_watch_check_claim', $missing, '2'),
        );

        // 4. The run lock, from two connections.
        $a = new FeedRunLock($site->luster(), 'watcher-check');
        $b = new FeedRunLock($site->luster(), 'watcher-check');
        $report->check('one connection takes the run lock', $a->take() && $a->stillHeld());
        $report->check('a second connection can\'t take it, and doesn\'t think it holds it', !$b->take() && !$b->stillHeld());
        $a->release();
        $report->check('once the first lets go, the second takes it', $b->take() && $b->stillHeld() && !$a->stillHeld());
        $other = new FeedRunLock($site->luster(), 'another-install');
        $report->check('another install on the same server has a lock of its own', $other->take());
        $other->release();
        unset($b);
        gc_collect_cycles();
        $c = new FeedRunLock($site->luster(), 'watcher-check');
        $report->check('a connection that closes lets go of the lock', $c->take());
        $c->release();

        $site->stopWebServer();
    }

    /**
     * Each table's CREATE TABLE, AUTO_INCREMENT counter left out, or null when it isn't there.
     *
     * @param list<string> $tables
     * @return array<string, ?string>
     */
    private static function definitions(PDO $pdo, array $tables): array
    {
        $found = [];
        foreach ($tables as $table) {
            try {
                $create = (string) ($pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1] ?? '');
                $found[$table] = preg_replace('/ AUTO_INCREMENT=\d+/', '', $create);
            } catch (\PDOException) {
                $found[$table] = null;
            }
        }

        return $found;
    }

    /**
     * @param array<string, ?string> $expected
     * @param array<string, ?string> $actual
     */
    private static function differences(array $expected, array $actual): string
    {
        $lines = [];
        foreach ($expected as $table => $create) {
            if (($actual[$table] ?? null) !== $create) {
                $lines[] = $table . ': expected ' . (string) $create . ' got ' . (string) ($actual[$table] ?? 'nothing');
            }
        }

        return implode(' | ', $lines);
    }
}
