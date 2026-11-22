<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use RuntimeException;
use ZipArchive;

/**
 * The compatibility bridges on a real site, the way an owner uses them: the bridge
 * ZIP is downloaded from the site's own admin, unpacked into a folder of old
 * include pages, and those pages are opened over HTTP.
 *
 * The web server runs with output_buffering=0 for this section, like many hosts.
 * One page prints HTML first with no setup line (the forms must say why they can't
 * start), one has Luster's setup line at the top, and one buffers itself (what a
 * host with buffering on does). The server is put back the way it was afterwards.
 *
 * The Fanatically set (Phase 6, unit 6-1a):
 *   - two includes on one page each show their own listing;
 *   - a listing picked by hand, then one found from $fanatically_listing_id;
 *   - a number with no link is an error on Affiliates and Codes, never the
 *     collective's;
 *   - the stats values a page prints are emptied when the next include finds nothing;
 *   - a collective file looks nothing up.
 *
 * The Listing Admin, Enthusiast and CodeSort sets (unit 6-1b), the same way:
 *   - two includes on one page; Listing Admin's $fKey = 0 is the collective's codes;
 *   - Enthusiast's $listing as a number and as a member table name, and a listing
 *     picked by hand beating it;
 *   - CodeSort's donation form for a linked listing, and an error for one with no link;
 *   - one page with Fanatically, Listing Admin and Enthusiast includes on it.
 */
final class CompatBridgesCheck
{
    private const ERROR_LINE = '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>';

    private const SOURCE = 'fanatically:bridge-check';

    /** Each set's bridge ZIP, and the folder of old pages it's unpacked into. */
    private const FOLDERS = [
        'fanatically'   => 'old-fanatically',
        'listing-admin' => 'old-listing-admin',
        'enthusiast'    => 'old-enthusiast',
        'codesort'      => 'old-codesort',
    ];

    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Compatibility bridges');

        $cats = (int) $ids['listing'];
        $dogs = self::addListing($report, $site);
        if ($dogs === null) {
            return;
        }

        $site->pdo()->prepare(
            'INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?), (?, ?, ?), (?, ?, ?)'
        )->execute([
            $cats, self::SOURCE, '7', $dogs, self::SOURCE, '8',
            $cats, 'listing-admin', '3', $dogs, 'listing-admin', '4',
            $dogs, 'codesort', '5',
        ]);

        $folders = [];
        foreach (self::FOLDERS as $set => $name) {
            $folder = self::unpack($report, $site, $set, $name);
            if ($folder === null) {
                return;
            }
            $folders[$set] = $folder;
        }
        self::writeFanaticallyPages($site, $folders['fanatically'], $dogs);
        self::writeOtherPages($site, $folders, $cats, $dogs);

        $site->stopWebServer();
        $site->startWebServer(['output_buffering=0']);
        try {
            self::checkFanatically($report, $site);
            self::checkOthers($report, $site);
        } finally {
            $site->stopWebServer();
            $site->startWebServer();
        }

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    private static function checkOthers(Report $report, LusterSite $site): void
    {
        $get = static fn(string $page): Page => $site->browser->get('/' . $page);

        $page = $get('old-listing-admin/two-listings.php');
        $report->check(
            'Listing Admin: two stats includes on one page show their own listing each',
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=Dogs]'),
            $page->excerpt(600),
        );

        $page = $get('old-listing-admin/codes.php');
        $report->check(
            "Listing Admin: \$fKey = 0 shows the collective's codes, and a number with no link is an error",
            $page->contains('fl-embed--codes')
                && substr_count($page->body, self::ERROR_LINE) === 1
                && $page->contains('Listing Admin listing 99 has no link in Luster')
                && $page->contains('[PAGE-END]'),
            $page->excerpt(600),
        );

        $page = $get('old-enthusiast/two-listings.php');
        $report->check(
            "Enthusiast: \$listing as a number, then as a member table name, each finds its listing",
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=Dogs]'),
            $page->excerpt(600),
        );

        $page = $get('old-enthusiast/by-hand.php');
        $report->check(
            "Enthusiast: a listing picked by hand beats the page's \$listing",
            $page->contains('[FIRST=Dogs]'),
            $page->excerpt(600),
        );

        $page = $get('old-codesort/codes.php');
        $report->check(
            'CodeSort: the donation form shows for a linked listing, and a number with no link is an error',
            $page->contains('fl-embed--codes-submit')
                && substr_count($page->body, self::ERROR_LINE) === 1
                && $page->contains('CodeSort listing 6 has no link in Luster')
                && $page->contains('[PAGE-END]'),
            $page->excerpt(600),
        );

        $page = $get('old-fanatically/mixed.php');
        $report->check(
            'Fanatically, Listing Admin and Enthusiast includes on one page each find their own listing',
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=Dogs]') && $page->contains('[THIRD=Cats]'),
            $page->excerpt(600),
        );

        foreach (['listing-admin' => 'Listing Admin', 'enthusiast' => 'Enthusiast'] as $set => $name) {
            $page = $get(self::FOLDERS[$set] . '/setup-line.php');
            $report->check(
                "{$name}: with buffering off and the setup line at the top, the join form shows",
                $page->contains('_luster_embed_form') && !$page->contains('sent some of its HTML'),
                $page->excerpt(600),
            );
        }
    }

    /**
     * The old Listing Admin, Enthusiast and CodeSort pages, and one page that mixes
     * includes from three folders.
     *
     * @param array<string, string> $folders
     */
    private static function writeOtherPages(LusterSite $site, array $folders, int $cats, int $dogs): void
    {
        $dogsTable = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$dogs]);
        $title     = "echo '[%s=' . \$luster_listing_title . ']';\n";
        $join      = static fn(string $setLine, string $file): string => self::setupLine($site) . "<!doctype html><title>An old page</title>\n"
            . "<?php {$setLine} require __DIR__ . '/{$file}'; ?>\n";

        $pages = [
            'listing-admin' => [
                'two-listings.php' => "<?php\n"
                    . "\$fKey = 3;\nrequire __DIR__ . '/show-stats.php';\n" . sprintf($title, 'FIRST')
                    . "\$fKey = 4;\nrequire __DIR__ . '/show-stats.php';\n" . sprintf($title, 'SECOND'),
                'codes.php' => "<?php ob_start();\n"
                    . "\$fKey = 0;\nrequire __DIR__ . '/show-codes.php';\n"
                    . "\$fKey = 99;\nrequire __DIR__ . '/show-codes.php';\necho '[PAGE-END]';\n",
                'setup-line.php' => $join('$fKey = 3;', 'show-join.php'),
            ],
            'enthusiast' => [
                'two-listings.php' => "<?php\n"
                    . "\$listing = {$cats};\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'FIRST')
                    . '$listing = ' . var_export($dogsTable, true) . ";\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'SECOND'),
                'by-hand.php' => "<?php\n"
                    . "\$listing = {$cats};\n\$luster_listing_id = {$dogs};\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'FIRST'),
                'setup-line.php' => $join("\$listing = {$cats};", 'show_join.php'),
            ],
            'codesort' => [
                'codes.php' => "<?php ob_start();\n"
                    . "\$listing = 5;\nrequire __DIR__ . '/show-donate.php';\n"
                    . "\$listing = 6;\nrequire __DIR__ . '/show-codes.php';\necho '[PAGE-END]';\n",
            ],
            'fanatically' => [
                'mixed.php' => "<?php\n"
                    . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                    . "\$fKey = 4;\nrequire __DIR__ . '/../old-listing-admin/show-stats.php';\n" . sprintf($title, 'SECOND')
                    . "\$listing = {$cats};\nrequire __DIR__ . '/../old-enthusiast/show_stats.php';\n" . sprintf($title, 'THIRD'),
            ],
        ];

        foreach ($pages as $set => $files) {
            foreach ($files as $name => $php) {
                file_put_contents($folders[$set] . '/' . $name, $php);
            }
        }
    }

    /** Luster's one-time setup line, as the admin's Embed Codes page gives it. */
    private static function setupLine(LusterSite $site): string
    {
        return "<?php defined('LUSTER_EMBED') || define('LUSTER_EMBED', " . var_export($site->root . '/public/embed', true)
            . "); require_once dirname(LUSTER_EMBED) . '/../vendor/autoload.php'; Luster\\Core\\View::serveEmbedAsset(); ?>\n";
    }

    private static function checkFanatically(Report $report, LusterSite $site): void
    {
        $get = static fn(string $page): Page => $site->browser->get('/old-fanatically/' . $page);

        $page = $get('two-listings.php');
        $report->check(
            'Fanatically: two stats includes on one page show their own listing each',
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=Dogs]'),
            $page->excerpt(600),
        );

        $page = $get('by-hand-then-found.php');
        $report->check(
            'Fanatically: a listing picked by hand, then the next include finds its own',
            $page->contains('[FIRST=Dogs]') && $page->contains('[SECOND=Cats]'),
            $page->excerpt(600),
        );

        $page = $get('not-found.php');
        $report->check(
            "Fanatically: a number with no link is an error on Affiliates and Codes, and the page carries on",
            substr_count($page->body, self::ERROR_LINE) === 2
                && $page->contains('has no link in Luster')
                && $page->contains('[PAGE-END]'),
            $page->excerpt(600),
        );

        $page = $get('stats-emptied.php');
        $report->check(
            "Fanatically: stats values are emptied when the next include finds nothing",
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=]'),
            $page->excerpt(600),
        );

        $page = $get('collective.php');
        $report->check(
            'Fanatically: a collective file needs no listing',
            $page->contains('fl-embed--owned') && !$page->contains(self::ERROR_LINE),
            $page->excerpt(600),
        );

        $page = $get('html-first.php');
        $report->check(
            'Fanatically: with buffering off and no setup line, the join form says why it can\'t start',
            $page->contains('this page sent some of its HTML before') && !$page->contains('_luster_embed_form'),
            $page->excerpt(600),
        );

        $page = $get('setup-line.php');
        $report->check(
            'Fanatically: with buffering off and the setup line at the top, the join form shows',
            $page->contains('_luster_embed_form') && !$page->contains('sent some of its HTML'),
            $page->excerpt(600),
        );

        $page = $get('buffered.php');
        $report->check(
            'Fanatically: on a page that buffers itself, the join form shows',
            $page->contains('_luster_embed_form') && !$page->contains('sent some of its HTML'),
            $page->excerpt(600),
        );
    }

    /** The old Fanatically pages, each next to the bridge files it includes. */
    private static function writeFanaticallyPages(LusterSite $site, string $folder, int $dogs): void
    {
        $setupLine = self::setupLine($site);
        $title     = "echo '[%s=' . \$luster_listing_title . ']';\n";

        $pages = [
            'two-listings.php' => "<?php\n"
                . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                . "\$fanatically_listing_id = 8;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'SECOND'),
            'by-hand-then-found.php' => "<?php\n"
                . "\$luster_listing_id = {$dogs};\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                . "unset(\$luster_listing_id);\n"
                . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'SECOND'),
            'not-found.php' => "<?php\n"
                . "\$fanatically_listing_id = 99;\nrequire __DIR__ . '/show-fanatically-affiliates.php';\n"
                . "require __DIR__ . '/show-fanatically-codes.php';\necho '[PAGE-END]';\n",
            'stats-emptied.php' => "<?php\n"
                . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                . "\$fanatically_listing_id = 99;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'SECOND'),
            'collective.php' => "<?php\n\$fanatically_listing_id = 99;\nrequire __DIR__ . '/show-fanatically-owned.php';\n",
            'html-first.php' => "<!doctype html><title>An old page</title>\n"
                . "<?php \$fanatically_listing_id = 7; require __DIR__ . '/show-fanatically-join.php'; ?>\n",
            'setup-line.php' => $setupLine . "<!doctype html><title>An old page</title>\n"
                . "<?php \$fanatically_listing_id = 7; require __DIR__ . '/show-fanatically-join.php'; ?>\n",
            'buffered.php' => "<?php ob_start(); ?><!doctype html><title>An old page</title>\n"
                . "<?php \$fanatically_listing_id = 7; require __DIR__ . '/show-fanatically-join.php'; ?>\n",
        ];

        foreach ($pages as $name => $php) {
            file_put_contents($folder . '/' . $name, $php);
        }
    }

    /** Downloads a set's bridge ZIP from the admin and unpacks it into a folder of the site. */
    private static function unpack(Report $report, LusterSite $site, string $set, string $folderName): ?string
    {
        $page = $site->browser->get('/public/admin/compat-bridge/' . $set);
        if (!$report->check("The {$set} bridge ZIP downloads", $page->status === 200 && str_starts_with($page->body, "PK"), $page->excerpt(300))) {
            return null;
        }

        $zipFile = $site->root . '/' . $folderName . '.zip';
        $folder  = $site->root . '/' . $folderName;
        file_put_contents($zipFile, $page->body);

        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException("The {$set} bridge ZIP doesn't open.");
        }
        $zip->extractTo($folder);
        $zip->close();
        unlink($zipFile);

        $bridge = (string) file_get_contents($folder . '/luster-bridge.php');
        $report->check(
            "The {$set} bridge ZIP fills in LUSTER_PATH",
            str_contains($bridge, var_export(str_replace('\\', '/', $site->root), true)) && !str_contains($bridge, '%%LUSTER_PATH%%'),
        );

        return $folder;
    }

    private static function addListing(Report $report, LusterSite $site): ?int
    {
        $site->browser->get('/public/admin/listings/add');
        $page = $site->browser->post('/public/admin/listings/add', [
            'subject'      => 'Bridge Check Dogs',
            'title'        => 'Dogs',
            'url'          => 'https://example.com/dogs/',
            'email'        => 'owner@example.com',
            'status'       => 'current',
            'listing_type' => 'listing',
            'opened'       => '2024-04-06',
            'description'  => 'A second listing for the bridge check.',
        ]);

        $id = $site->value('SELECT listingid FROM owned WHERE subject = ?', ['Bridge Check Dogs']);
        if (!$report->check('A second listing for the bridge pages', $id !== false, $page->excerpt())) {
            return null;
        }

        return (int) $id;
    }
}
