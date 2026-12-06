<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Support\NetworkUpdates\UpdatePostReader;
use Luster\Support\OwnListings\OwnListingsEmail;
use Luster\Support\OwnListings\OwnListingsRepo;
use Luster\Support\OwnListings\OwnListingsWatch;
use PDO;

/**
 * Your own listings at risk (own-listings plan W5b) on a real server: Migration 122
 * makes what the installer makes, the merged spellings are stored and replaced, and
 * warnings, Dealt with it, Not mine, noting what was found once (the duplicate key a
 * second time) and deleting a listing's rows all work, with the Dashboard showing it.
 *
 * Runs on the site WishlistWatcherCheck updated from v1.0.0-6 (its migrations have run
 * by then), next to the fresh install.
 */
final class OwnListingsCheck
{
    private const TABLES = ['lstr_own_listing_alerts', 'lstr_own_listing_not_mine', 'lstr_network_update_mentions'];

    public static function run(Report $report, LusterSite $main, LusterSite $site): void
    {
        $report->section('Your own listings at risk: Migration 122 and its queries');

        $fresh    = self::definitions($main->pdo());
        $migrated = self::definitions($site->pdo());
        $report->check('a fresh install makes the two tables and the spellings column', !in_array(null, $fresh, true) && str_contains((string) $fresh['lstr_network_update_mentions'], '`subject_spellings`'));
        $report->check('Migration 122 makes them exactly as the installer does', $migrated === $fresh, self::differences($fresh, $migrated));

        // Migration 122 asked for the stored posts to be read again; a check does it.
        $asked = (string) $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?', [NetworkUpdatesRepo::READ_AGAIN]);
        $repo  = new NetworkUpdatesRepo($site->luster());
        $report->check(
            'Migration 122 asks for the stored posts to be read again, and the next check does it once',
            preg_match('/^\d+ [0-9a-f]{16}$/', $asked) === 1 && $repo->readAgainIfAsked()
                && $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?', [NetworkUpdatesRepo::READ_AGAIN]) === ''
                && !$repo->readAgainIfAsked(),
            $asked,
        );

        // The merged spellings.
        $now  = time();
        $post = new UpdatePost('tfl', 910001, 'Movies: Overdue', 'https://thefanlistings.org/updates/?p=910001', $now - 3600, ['Movies'], '<p><strong>Overdue</strong><br />C++<br />C#</p>');
        $first = $repo->storePost($post, UpdatePostReader::read($post), $now);
        $id    = $first->added[0] ?? 0;
        $report->check('two spellings in one section are one mention with the other spelling kept', count($first->added) === 1 && $site->value('SELECT subject_spellings FROM lstr_network_update_mentions WHERE id = ?', [$id]) === '["C#"]');

        $edited = new UpdatePost('tfl', 910001, $post->title, $post->url, $post->publishedAt, $post->categories, '<p><strong>Overdue</strong><br />C#</p>');
        $second = $repo->storePost($edited, UpdatePostReader::read($edited), $now + 1);
        $report->check(
            'an edit leaving one spelling keeps the id and clears the column',
            $second->kept === [$id] && $site->value('SELECT subject_spellings FROM lstr_network_update_mentions WHERE id = ?', [$id]) === null
                && $site->value('SELECT subject FROM lstr_network_update_mentions WHERE id = ?', [$id]) === 'C#',
        );

        // A listing, its warning and what the owner does with it.
        $sharp = self::listing($site, 'Sharp FL', 'C#');
        $home  = self::listing($site, 'Home FL', 'Home');
        foreach (['Songs' => 910002, 'Movies' => 910003] as $category => $postId) {
            $p = new UpdatePost('tfl', $postId, $category . ': Overdue', 'https://thefanlistings.org/updates/?p=' . $postId, $now - ($postId - 910000) * 600, [$category], '<p><strong>Overdue</strong><br />Home</p>');
            $repo->storePost($p, UpdatePostReader::read($p), $now);
        }
        (new SiteSettingsRepo($site->luster()))->set(OwnListingsWatch::ENABLED, '1');
        $watch = OwnListingsWatch::for($site->luster(), $site->config());

        $warnings = $watch->warnings();
        $byListing = [];
        foreach ($warnings as $w) {
            $byListing[$w->listingId][] = $w;
        }
        $report->check('the C# listing is warned, certain', count($byListing[$sharp] ?? []) === 1 && ($byListing[$sharp][0]->certain ?? false));
        $report->check('the name under two categories is warned twice, each may not be yours', count($byListing[$home] ?? []) === 2 && !$byListing[$home][0]->certain && !$byListing[$home][1]->certain);

        $report->check('a check notes each warning once (the second time is the duplicate key)', $watch->record('automatic', $now) === 3 && $watch->record('automatic', $now) === 0
            && (int) $site->value('SELECT COUNT(*) FROM lstr_own_listing_alerts') === 3);

        // WishlistWatcherCheck stopped the site's web server; the session it signed in with is kept.
        $site->startWebServer();
        try {
            $page = $site->browser->get('/public/admin');
        } finally {
            $site->stopWebServer();
        }
        $report->check('the Dashboard shows the warnings', $page->status === 200 && $page->contains('Sharp FL') && $page->contains('Not mine'), $page->excerpt());

        $report->check('Dealt with it puts it away', $watch->dealtWith($sharp, 'tfl', $id) && !in_array($sharp, array_map(static fn($w): int => $w->listingId, $watch->warnings()), true));

        $movies = $byListing[$home][1];
        $report->check('Not mine on one category makes the other certain', $watch->notMine($home, 'tfl', $movies->mentionId)
            && array_map(static fn($w): array => [$w->listingId, $w->certain], array_values(array_filter($watch->warnings(), static fn($w): bool => $w->listingId === $home))) === [[$home, true]]);

        $repoOwn = new OwnListingsRepo($site->luster());
        $repoOwn->addNotMine($home, 'tfl', $movies->contextKey, 'Movies', $now);
        $report->check('saying Not mine twice keeps one row', (int) $site->value('SELECT COUNT(*) FROM lstr_own_listing_not_mine') === 1);

        // Deleting the listing the way the owner does: Owned Listings, then Delete, so the
        // real ListingController::purgeListingData() runs (it can't on the unit tests' SQLite).
        // The other listing has a Not mine choice of its own that must stay.
        $repoOwn->addNotMine($sharp, 'tfl', str_repeat('a', 64), 'Songs', $now);
        $site->startWebServer();
        try {
            $site->browser->get('/public/admin/listings');
            $deleted = $site->browser->post('/public/admin/listings/' . $home . '/delete');
        } finally {
            $site->stopWebServer();
        }
        $report->check(
            "deleting a listing in the admin deletes its warnings and its Not mine rows, and nobody else's",
            $deleted->contains('deleted successfully')
                && $site->value('SELECT listingid FROM owned WHERE listingid = ?', [$home]) === false
                && (int) $site->value('SELECT COUNT(*) FROM lstr_own_listing_alerts WHERE fanlisting_id = ?', [$home]) === 0
                && (int) $site->value('SELECT COUNT(*) FROM lstr_own_listing_not_mine WHERE fanlisting_id = ?', [$home]) === 0
                && (int) $site->value('SELECT COUNT(*) FROM lstr_own_listing_alerts WHERE fanlisting_id = ?', [$sharp]) === 1
                && (int) $site->value('SELECT COUNT(*) FROM lstr_own_listing_not_mine WHERE fanlisting_id = ?', [$sharp]) === 1,
            $deleted->excerpt(),
        );

        // The email (W5c): switching on takes a starting point, a warning after it waits,
        // and the job sends it once, under its own lock.
        $watch->switchTo(false);
        $watch->switchTo(true);
        $watch->record('automatic', $now);
        $comet = self::listing($site, 'Comet FL', 'Comet');
        $site->pdo()->prepare("UPDATE owned SET email = 'comet@example.com' WHERE listingid = ?")->execute([$comet]);
        $p = new UpdatePost('tfl', 910004, 'Movies: Overdue', 'https://thefanlistings.org/updates/?p=910004', $now - 60, ['Movies'], '<p><strong>Overdue</strong><br />Comet</p>');
        $repo->storePost($p, UpdatePostReader::read($p), $now);
        $watch->record('automatic', $now);
        $report->check(
            'after the starting point, a new warning waits for an email and the older ones don\'t',
            array_map('intval', array_column($site->rows("SELECT fanlisting_id FROM lstr_own_listing_alerts WHERE email_state = 'waiting'"), 'fanlisting_id')) === [$comet],
        );

        $sent  = [];
        $email = OwnListingsEmail::for($site->luster(), $site->config());
        $other = new FeedRunLock($site->luster(), (string) $site->config()->get('db_name', ''), FeedRunLock::EMAIL_PREFIX);
        $report->check('another connection holding the email lock keeps the job away', $other->take() && $email->run(static function () use (&$sent): void {
            $sent[] = 'no';
        }, true) === 'still running' && $sent === []);
        $other->release();

        $outcome = $email->run(static function (string $to, string $subject, string $body) use (&$sent): void {
            $sent[] = $to;
        }, true);
        $report->check(
            'the job sends it to the listing\'s own email, once',
            $outcome === 'sent 1' && $sent === ['comet@example.com']
                && $site->value("SELECT email_state FROM lstr_own_listing_alerts WHERE fanlisting_id = ?", [$comet]) === 'sent'
                && $email->run(static function () use (&$sent): void {
                    $sent[] = 'again';
                }, true) === 'nothing to send' && $email->dueAt() === null,
            $outcome . ' ' . implode(',', $sent),
        );

        $errors = $site->newDatabaseErrors();
        $report->check('with no database errors', $errors === [], implode(' | ', $errors));
    }

    private static function listing(LusterSite $site, string $title, string $subject): int
    {
        $site->pdo()->prepare(
            "INSERT INTO owned (title, subject, dbtable, email, url, status, opened, additional)
             VALUES (?, ?, '', 'owner@example.com', ?, 2, '2010-01-01', '')"
        )->execute([$title, $subject, 'https://example.com/' . strtolower(preg_replace('/\W+/', '', $title) ?? 'x') . '/']);
        $id = (int) $site->pdo()->lastInsertId();
        $site->pdo()->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, approved_by) VALUES (?, ?)')->execute([$id, 'tfl']);

        return $id;
    }

    /** @return array<string, ?string> */
    private static function definitions(PDO $pdo): array
    {
        $found = [];
        foreach (self::TABLES as $table) {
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
