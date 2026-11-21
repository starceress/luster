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
 */
final class CompatBridgesCheck
{
    private const ERROR_LINE = '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>';

    private const SOURCE = 'fanatically:bridge-check';

    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Compatibility bridges');

        $cats = (int) $ids['listing'];
        $dogs = self::addListing($report, $site);
        if ($dogs === null) {
            return;
        }

        $site->pdo()->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?), (?, ?, ?)')
            ->execute([$cats, self::SOURCE, '7', $dogs, self::SOURCE, '8']);

        $folder = self::unpack($report, $site, 'fanatically', 'old-fanatically');
        if ($folder === null) {
            return;
        }
        self::writeFanaticallyPages($site, $folder, $dogs);

        $site->stopWebServer();
        $site->startWebServer(['output_buffering=0']);
        try {
            self::checkFanatically($report, $site);
        } finally {
            $site->stopWebServer();
            $site->startWebServer();
        }

        FreshInstallCheck::checkNothingWasLogged($report, $site);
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
        $setupLine = "<?php defined('LUSTER_EMBED') || define('LUSTER_EMBED', " . var_export($site->root . '/public/embed', true)
            . "); require_once dirname(LUSTER_EMBED) . '/../vendor/autoload.php'; Luster\\Core\\View::serveEmbedAsset(); ?>\n";
        $title = "echo '[%s=' . \$luster_listing_title . ']';\n";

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
