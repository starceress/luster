<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Repositories\ListingRepo;
use Luster\Repositories\MemberRepo;

/**
 * On most Linux hosts `CapitalFans` and `capitalfans` are different tables. On Windows
 * they're always the same one, so code that gets a capital wrong works there and breaks
 * here. This uses a member table the way an old Enthusiast install would have named it.
 */
final class CapitalsCheck
{
    private const TABLE = 'CapitalFans';

    /**
     * @param array<string, int|string> $ids
     * @return array<string, int|string> $ids, plus the listing made here.
     */
    public static function run(Report $report, DatabaseServer $server, LusterSite $site, array $ids): array
    {
        $report->section('Table names with capitals');

        $caseSensitive = $server->capitalsRule() === 0;
        $report->note($caseSensitive
            ? 'this server treats CapitalFans and capitalfans as different tables'
            : 'this server treats CapitalFans and capitalfans as one table, so GitHub is what really tests this');

        $listingId = self::makeAnOldListing($site);
        $ids['capitals_listing'] = $listingId;

        $repo = new MemberRepo($site->luster(), $site->config());
        $report->check('a member table with capitals is found by its own name', $repo->hasTable(self::TABLE));
        if ($caseSensitive) {
            $report->check('and the same name in small letters is not it', !$repo->hasTable(strtolower(self::TABLE)));
        }

        $columns = array_column($site->luster()->tableColumns(self::TABLE), 'name');
        $report->check('its columns can be read', in_array('email', $columns, true), implode(', ', $columns));

        $page = $site->browser->get('/public/admin/members/' . $listingId);
        $report->check('its members page opens and shows the member', $page->status === 200 && $page->contains('Old Fan'), $page->excerpt());

        $embed = $site->browser->get('/embed-host.php?embed=members&listing=' . $listingId);
        $report->check('its public member list counts the member', $embed->status === 200 && str_contains($embed->text(), 'Canada (1)'), $embed->excerpt());

        self::addAMember($report, $site, $listingId);
        self::addAField($report, $site, $listingId);
        self::addAListingWhoseNameIsTaken($report, $site);
        self::renameTheTable($report, $site, $listingId);

        FreshInstallCheck::checkNothingWasLogged($report, $site);

        return $ids;
    }

    /** The table definition is Enthusiast 3.1.5's own (mod_setup.php). */
    private static function makeAnOldListing(LusterSite $site): int
    {
        $table = self::TABLE;
        $pdo   = $site->pdo();

        $pdo->exec(
            "CREATE TABLE `{$table}` (
                `email` VARCHAR(64) NOT NULL DEFAULT '', `name` VARCHAR(128) NOT NULL DEFAULT '',
                `country` VARCHAR(128) NOT NULL DEFAULT '', `url` VARCHAR(255) DEFAULT NULL,
                `pending` TINYINT(1) NOT NULL DEFAULT 0, `password` VARCHAR(255) NOT NULL DEFAULT '',
                `showemail` TINYINT(1) NOT NULL DEFAULT 1, `showurl` TINYINT(1) NOT NULL DEFAULT 1,
                `added` DATE DEFAULT NULL, PRIMARY KEY (`email`), FULLTEXT (`email`, `name`, `country`, `url`)
            ) ENGINE=MyISAM"
        );
        $pdo->exec("INSERT INTO `{$table}` (email, name, country, pending, added) VALUES ('oldfan@example.com', 'Old Fan', 'Canada', 0, '2010-01-02')");
        $pdo->exec(
            "INSERT INTO owned (dbtable, title, subject, email, url, status, opened, additional)
             VALUES ('{$table}', 'Capital Fans', 'Capital Fans', 'owner@example.com', 'https://example.com/capital/', 2, '2010-01-01', '')"
        );

        return (int) $pdo->lastInsertId();
    }

    private static function addAMember(Report $report, LusterSite $site, int $listingId): void
    {
        $site->browser->get('/public/admin/members/add?listing_id=' . $listingId);
        $page = $site->browser->post('/public/admin/members/add', [
            'listing_id' => (string) $listingId,
            'name'       => 'New Fan',
            'email'      => 'newfan@example.com',
            'url'        => '',
            'country'    => 'Japan',
            'showurl'    => '1',
            'status'     => 'approved',
            'email_fan'  => '0',
        ]);

        $count = (int) $site->value('SELECT COUNT(*) FROM `' . self::TABLE . "` WHERE email = 'newfan@example.com'");
        $report->check('Add Member writes to it', $count === 1, $page->excerpt());
    }

    private static function addAField(Report $report, LusterSite $site, int $listingId): void
    {
        $site->browser->get('/public/admin/listings/' . $listingId . '/fields');
        $page = $site->browser->post('/public/admin/listings/' . $listingId . '/fields/add', [
            'field_name' => 'best_song', 'name' => 'best_song', 'field_label' => 'Best Song', 'label' => 'Best Song', 'field_type' => 'text', 'type' => 'text',
        ]);

        $columns = array_column($site->luster()->tableColumns(self::TABLE), 'name');
        $report->check('adding a field changes the right table', in_array('best_song', $columns, true), $page->excerpt());
    }

    /** Luster has to spot that the name it would pick is taken, whatever the capitals. */
    private static function addAListingWhoseNameIsTaken(Report $report, LusterSite $site): void
    {
        $site->browser->get('/public/admin/listings/add');
        $page = $site->browser->post('/public/admin/listings/add', [
            'subject' => 'capitalfans', 'title' => 'capitalfans', 'url' => 'https://example.com/other/', 'email' => 'owner@example.com',
            'status'  => 'current', 'listing_type' => 'listing', 'opened' => '2024-04-01',
        ]);

        $table = (string) $site->value("SELECT dbtable FROM owned WHERE subject = 'capitalfans'");
        $report->check('a new listing named like it gets a table of its own', $table !== '' && strcasecmp($table, self::TABLE) !== 0, 'table: ' . $table . ' ' . $page->excerpt());
    }

    private static function renameTheTable(Report $report, LusterSite $site, int $listingId): void
    {
        $repo   = new ListingRepo($site->luster(), $site->config());
        $before = $repo->getById($listingId);
        $report->check('the listing reads back with its table name exactly as saved', ($before->dbprefix ?? '') === self::TABLE, 'got: ' . ($before->dbprefix ?? 'nothing'));
    }
}
