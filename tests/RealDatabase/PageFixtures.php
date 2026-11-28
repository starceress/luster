<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use Luster\Repositories\TemplateRevisionRepo;

/**
 * Turns on every add-on and adds one of each thing a page needs a record of. Without
 * these, the page walk would only ever see "not found" and never run the real page.
 */
final class PageFixtures
{
    public const JOINED_NAME     = 'A Joined Listing';
    public const JOINED_CATEGORY = 'Music';
    public const KIM_NAME        = 'A Kept Fan';
    public const LISTING_NEWS    = 'Listing News';
    public const COLLECTIVE_NEWS = 'Collective News';
    public const WISHED_SUBJECT  = 'A Wished Subject';
    public const RULES_TEXT      = 'Be kind to each other.';

    /**
     * @param array<string, int|string> $ids
     * @return array<string, int|string> $ids, plus what was made here.
     */
    public static function add(Report $report, LusterSite $site, array $ids): array
    {
        self::installAddons($report, $site);

        $listing = (int) $ids['listing'];

        $ids['category'] = (int) $site->value('SELECT id FROM lstr_categories ORDER BY id LIMIT 1');

        $ids['joined'] = self::insert($site, 'lstr_joined', [
            'name'        => self::JOINED_NAME,
            'url'         => 'https://example.com/joined/',
            'category'    => self::JOINED_CATEGORY,
            'date_joined' => '2024-01-02',
        ]);

        self::addCode($site, $listing, 'check-code.gif');
        self::addCode($site, null, 'check-collective-code.gif');

        $revisions = [
            'revision_listing'    => [$listing, 'stats_template'],
            'revision_global'     => [TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'listing_default_stats_template'],
            'revision_collective' => [TemplateRevisionRepo::COLLECTIVE_ID, 'owned_template'],
        ];
        foreach ($revisions as $name => [$owner, $key]) {
            $ids[$name] = self::insert($site, 'lstr_template_revisions', [
                'fanlisting_id' => $owner,
                'template_key'  => $key,
                'value'         => 'An older version of this template.',
            ]);
        }

        $ids['adoption'] = self::insert($site, 'lstr_adoption_applications', [
            'fanlisting_id' => $listing,
            'name'          => 'A Hopeful Owner',
            'email'         => 'hopeful@example.com',
            'url'           => 'https://example.com/hopeful/',
            'status'        => 'approved',
        ]);

        $site->pdo()->prepare('UPDATE lstr_fanlisting_settings SET for_adoption = 1 WHERE fanlisting_id = :id')
            ->execute(['id' => $listing]);

        $ids['kim'] = self::insert($site, 'lstr_kim_members', [
            'fanlisting_id' => $listing,
            'name'          => self::KIM_NAME,
            'email'         => 'kept@example.com',
            'password'      => 'not-a-real-hash',
            'pending'       => 0,
        ]);

        $ids['newsfeed'] = self::insert($site, 'lstr_newsfeed', [
            'fanlisting_id' => $listing,
            'title'         => self::LISTING_NEWS,
            'body'          => 'Something happened.',
            'posted_at'     => '2024-05-01 12:00:00',
        ]);
        self::insert($site, 'lstr_newsfeed', [
            'fanlisting_id' => null,
            'title'         => self::COLLECTIVE_NEWS,
            'body'          => 'Something happened everywhere.',
            'posted_at'     => '2024-05-02 12:00:00',
        ]);

        $ids['wishlist'] = self::insert($site, 'lstr_wishlist', [
            'subject'  => self::WISHED_SUBJECT,
            'url'      => 'https://example.com/wish/',
            'added_at' => '2024-02-03',
        ]);

        foreach ([$listing, (int) $ids['capitals_listing']] as $ruleListing) {
            self::insert($site, 'lstr_rules', ['fanlisting_id' => $ruleListing, 'body' => self::RULES_TEXT]);
        }

        $ids['reset_token'] = self::addAdminResetToken($site, (int) $ids['admin']);

        // A finished import with its saved report, for the import history's pages.
        $run = (new ImportReport(
            ImportReport::header('enthusiast', 'Enthusiast', (int) $ids['admin'], 'check', 'sql_file', ['Members'], 'skip', 'none', [], '2024-05-03T12:00:00Z'),
            ImportReport::FINISHED,
            new ImportResult([['type' => 'Members', 'imported' => 1, 'skipped' => 0, 'warnings' => [], 'errors' => [], 'skipped_items' => []]], [], 1.0, 'enthusiast_unprefixed'),
        ))->finishedAt('2024-05-03T12:01:00Z');
        $ids['import_run'] = self::insert($site, 'lstr_import_runs', [
            'source'           => 'enthusiast',
            'admin_id'         => (int) $ids['admin'],
            'started_at'       => '2024-05-03 12:00:00',
            'finished_at'      => '2024-05-03 12:01:00',
            'outcome'          => 'finished',
            'report'           => $run->encode(),
            'imported'         => 1,
            'skipped'          => 0,
            'problems'         => 0,
            'pictures_missing' => 0,
        ]);

        return $ids;
    }

    /** Through the real Add-ons page. A new add-on folder gets picked up here on its own. */
    private static function installAddons(Report $report, LusterSite $site): void
    {
        foreach (glob(LusterSite::repoRoot() . '/src/Addons/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $key = basename($folder);

            $site->browser->get('/public/admin/addons');
            $page = $site->browser->post('/public/admin/addons/install', ['addon_key' => $key]);

            $installed = (int) $site->value('SELECT COUNT(*) FROM lstr_addons WHERE addon_key = :key', ['key' => $key]);
            $report->check("the {$key} add-on installs", $installed === 1, $page->excerpt());
        }
    }

    /** The export pages zip the real image files, so a row needs its file on disk too. */
    private static function addCode(LusterSite $site, ?int $listing, string $filename): void
    {
        $folder = $site->root . '/public/uploads/codes';
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        file_put_contents($folder . '/' . $filename, 'GIF89a');

        self::insert($site, 'lstr_codes', [
            'fanlisting_id' => $listing,
            'filename'      => $filename,
            'width'         => 88,
            'height'        => 31,
        ]);
    }

    /** The expiry is worked out by the database, the same clock that checks it. */
    private static function addAdminResetToken(LusterSite $site, int $adminId): string
    {
        $token = 'page-walk-reset-token';

        $site->pdo()->prepare(
            'INSERT INTO lstr_password_resets (admin_user_id, token_hash, expires_at)
             VALUES (:admin, :hash, DATE_ADD(NOW(), INTERVAL 1 DAY))'
        )->execute(['admin' => $adminId, 'hash' => hash('sha256', $token)]);

        return $token;
    }

    /** @param array<string, scalar|null> $row */
    private static function insert(LusterSite $site, string $table, array $row): int
    {
        $columns = '`' . implode('`, `', array_keys($row)) . '`';
        $values  = ':' . implode(', :', array_keys($row));

        $site->pdo()->prepare("INSERT INTO `{$table}` ({$columns}) VALUES ({$values})")->execute($row);

        return (int) $site->pdo()->lastInsertId();
    }
}
