<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\TemplateRescueReportText;
use Luster\Tests\Unit\Support\RunsTemplateRescue;
use PHPUnit\Framework\TestCase;

/**
 * The report's "Download everything to copy by hand" (5C-5): each file left to copy
 * by hand, once, at its path, exactly as the owner wrote it, with report.txt; the
 * upload it names; and its file in storage/cache, gone once it's sent.
 */
final class TemplateRescueBundleTest extends TestCase
{
    use RunsTemplateRescue;

    private const F = 'fanatically/templates/display/';

    private const CODES_PAGE = '<div class="mine-codes"><p>Link back to <a href="{listing_url}">{subject}</a> at {title}.</p>{codes_list}{no_codes}{donation_button}{donation_form}</div>';

    /**
     * Every file left to copy by hand is in it once, at its path, with its exact
     * bytes: ready but not picked (a file with two places, and a page with its
     * Success Message, still once), waiting, copy by hand (an item joined into a page
     * that can't come over too), and never used. What came over, what wasn't saved
     * as the same as the Global Template, Fanatically's defaults and what couldn't be
     * read aren't. report.txt has every section, and nothing is left in storage/cache.
     *
     * @runInSeparateProcess
     */
    public function testTheDownloadHoldsEachFileLeftToCopyOnceWithItsReport(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $f          = self::F;
        $files      = [
            $f . 'stats.php'                    => "<p>Site {title}</p>\r\n",
            'moon/templates/stats.php'          => "<p>Site {title}</p>\r\n",
            'sun/templates/stats.php'           => '<p>Sun {title}</p>',
            $f . 'codes.php'                    => self::CODES_PAGE,
            'moon/templates/join.php'           => '<div class="j">{if_success}<p>Thanks for joining {title}!</p>{/if_success}{if_form}{form}{/if_form}</div>',
            $f . 'members.php'                  => "  <p><img src=\"/fanatically/images/m.png\">{name}</p>\r\n\r\n",
            $f . 'affiliates.php'               => '<section class="site">{affiliates}{apply_button}</section>',
            $f . 'affiliate-item.php'           => '<li class="mine">{affiliate_name}</li>',
            $f . 'owned-listings.php'           => '<section class="mine">{content}</section>',
            $f . 'owned-listings-past.php'      => '<div><?php echo "past"; ?>{content}</div>',
            $f . 'owned-listing-item.php'       => '<p class="row">{listing_subject}</p>',
            'moon/templates/owned-listings.php' => '<p>Never read from here</p>',
            $f . 'kim.php'                      => '<p>Stock KIM</p>',
            'fanatically/admin/default-templates/display/kim.php' => '<p>Stock KIM</p>',
            $f . 'rules.php'                    => str_repeat('x', 600 * 1024),
        ];
        $this->upload($controller, $files);
        $this->matchFolders($controller, ['moon' => $moon]);
        $this->submit($controller, [$this->rowOf($f . 'stats.php'), $this->rowOf('moon/templates/stats.php')]);
        self::assertSame(['skipped'], $this->groupsOf($controller, 'moon/templates/stats.php', true), 'The fixture skips Moon\'s');

        [$bytes, $response] = $this->bundle($controller);
        self::assertNull($response->getRedirectUrl(), (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertTrue($response->isAlreadySent(), 'Nothing follows the ZIP, not even a header that would replace application/zip');
        $got = $this->filesIn($bytes);

        $left = [
            'sun/templates/stats.php',            // waiting: its folder isn't matched
            $f . 'codes.php',                     // ready at two places, picked at neither
            'moon/templates/join.php',            // ready, its page and its Success Message
            $f . 'members.php',                   // copy by hand, spaces and all
            $f . 'affiliates.php',                // ready, not picked
            $f . 'affiliate-item.php',            // only named on its page's lines
            $f . 'owned-listings.php',            // ready, not picked
            $f . 'owned-listings-past.php',       // copy by hand (PHP)
            $f . 'owned-listing-item.php',        // part of the past page, which can't come over
            'moon/templates/owned-listings.php',  // never used
        ];
        $want = array_merge($left, ['report.txt']);
        sort($want);
        $names = array_keys($got);
        sort($names);
        self::assertSame($want, $names, 'Each file left to copy, once, and report.txt');
        foreach ($left as $path) {
            self::assertSame($files[$path], $got[$path], $path . ' exactly as written, never a translation');
        }

        $report = $got['report.txt'];
        foreach ([
            "Imported\n--------",
            'Global Templates: Stats',
            'Not saved: it came out the same as the Global Template you imported',
            "Ready, not imported\n",
            'Global Templates: Codes',
            "Not matched to a listing\n",
            'sun/templates/stats.php',
            "Copy by hand\n",
            'Part of your past page in ' . $f . 'owned-listings-past.php, which can\'t come over: it has PHP in it.',
            "Fanatically didn't use these\n",
            "Fanatically's own defaults\n",
            $f . 'kim.php',
            "Files Luster couldn't read\n",
            $f . 'rules.php',
            "It's over 512 KB.",
            "Addresses in your templates\n",
            '/fanatically/images/m.png  (in your Fanatically folder)',
        ] as $said) {
            self::assertStringContainsString($said, $report);
        }
        self::assertSame([], glob($this->base . '/storage/cache/tpl_rescue_*.zip') ?: [], 'Nothing left in storage/cache');

        self::assertStringContainsString(
            '/admin/import/fanatically/templates/bundle?upload=' . $_SESSION['lstr_tpl_rescue_handle'] . '" class="btn btn-secondary">Download everything to copy by hand</a>',
            $this->reportPage($controller)->getBody(),
            'The report links to it, for its own upload',
        );
    }

    /**
     * The download names its upload: after another ZIP is uploaded, the first one's
     * download is still its own. One that isn't imported yet sends you to the
     * preview, and another admin's is refused.
     *
     * @runInSeparateProcess
     */
    public function testTheDownloadIsAlwaysItsOwnUploads(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [self::F . 'collective-stats.php' => '<p>{owned_count}</p>', self::F . 'members.php' => '<p>A {name}</p>']);
        $this->submit($controller, [$this->rowOf(self::F . 'collective-stats.php')]);
        $handleA = (string) $_SESSION['lstr_tpl_rescue_handle'];

        $this->upload($controller, [self::F . 'members.php' => '<p>B {name}</p>']);
        [$bytes] = $this->bundle($controller, $handleA);
        self::assertSame('<p>A {name}</p>', $this->filesIn($bytes)[self::F . 'members.php']);

        [, $response] = $this->bundle($controller);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl(), 'Not imported yet');

        $_SESSION['lstr_admin_id'] = 2;
        [, $response] = $this->bundle($controller, $handleA);
        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertStringContainsString('does not belong', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /**
     * A download that can't be put together says so on the report, and leaves no
     * file behind.
     *
     * @runInSeparateProcess
     */
    public function testADownloadThatCantBeBuiltLeavesNothingBehind(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [self::F . 'collective-stats.php' => '<p>{owned_count}</p>', self::F . 'members.php' => '<p>{name}</p>']);
        $this->submit($controller, [$this->rowOf(self::F . 'collective-stats.php')]);

        // The saved text of a file left to copy no longer lines up with its row.
        $entries = $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.entries';
        $lines   = file($entries, FILE_IGNORE_NEW_LINES);
        $members = $this->rowOf(self::F . 'members.php');
        $entry   = json_decode($lines[$members], true, 512, JSON_THROW_ON_ERROR);
        $entry['path'] = 'somewhere/else.php';
        $lines[$members] = json_encode($entry, JSON_THROW_ON_ERROR);
        file_put_contents($entries, implode("\n", $lines) . "\n");

        [$bytes, $response] = $this->bundle($controller);
        self::assertSame('', $bytes);
        self::assertStringEndsWith('/admin/import/fanatically/templates/report?upload=' . $_SESSION['lstr_tpl_rescue_handle'], (string) $response->getRedirectUrl());
        self::assertStringStartsWith('Luster couldn\'t put the download together (a saved file doesn\'t match the report)', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame([], glob($this->base . '/storage/cache/tpl_rescue_*.zip') ?: [], 'Nothing left in storage/cache');
    }

    /**
     * Saved texts that stop early, at the end of a whole line, or a file's saved
     * line without its text: the download is refused, never a ZIP without that file
     * (its report.txt still listing it) or with an empty one in its place. The
     * file's own Download refuses a line without its text too.
     *
     * @runInSeparateProcess
     */
    public function testADownloadMissingASavedFileIsRefused(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [self::F . 'collective-stats.php' => '<p>{owned_count}</p>', self::F . 'members.php' => '<p>{name}</p>']);
        $this->submit($controller, [$this->rowOf(self::F . 'collective-stats.php')]);
        $handle  = (string) $_SESSION['lstr_tpl_rescue_handle'];
        $entries = $this->base . '/storage/cache/tpl_rescue_' . $handle . '.entries';
        $whole   = (string) file_get_contents($entries);
        $lines   = file($entries, FILE_IGNORE_NEW_LINES);
        $members = $this->rowOf(self::F . 'members.php');
        self::assertSame(count($lines) - 1, $members, 'The fixture saves members.php last, after a whole line');
        $entry = json_decode($lines[$members], true, 512, JSON_THROW_ON_ERROR);
        $noText = $entry;
        unset($noText['content']);

        $damaged = [
            'stops before members.php'        => ['a saved file is missing', array_slice($lines, 0, $members)],
            'members.php has no text'         => ['a saved file is missing its text', array_replace($lines, [$members => json_encode($noText, JSON_THROW_ON_ERROR)])],
            'members.php\'s text is a number' => ['a saved file is missing its text', array_replace($lines, [$members => json_encode(['content' => 12] + $entry, JSON_THROW_ON_ERROR)])],
        ];
        foreach ($damaged as $case => [$said, $saved]) {
            file_put_contents($entries, implode("\n", $saved) . "\n");
            unset($_SESSION['lstr_flash_error']);
            [$bytes, $response] = $this->bundle($controller);
            self::assertSame('', $bytes, $case);
            self::assertStringEndsWith('/admin/import/fanatically/templates/report?upload=' . $handle, (string) $response->getRedirectUrl(), $case);
            self::assertStringStartsWith('Luster couldn\'t put the download together (' . $said . ')', (string) ($_SESSION['lstr_flash_error'] ?? ''), $case);
            self::assertSame([], glob($this->base . '/storage/cache/tpl_rescue_*.zip') ?: [], $case . ': nothing left in storage/cache');
        }

        // The file's own Download is refused the same way, never an empty file.
        file_put_contents($entries, implode("\n", $damaged['members.php has no text'][1]) . "\n");
        unset($_SESSION['lstr_flash_error']);
        [$one, $response] = $this->ownDownload($controller, $members);
        self::assertSame('', $one);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl());
        self::assertSame('Luster couldn\'t read the saved preview. Upload the ZIP again.', $_SESSION['lstr_flash_error'] ?? null);

        file_put_contents($entries, $whole);
        [$bytes] = $this->bundle($controller);
        self::assertSame('<p>{name}</p>', $this->filesIn($bytes)[self::F . 'members.php'] ?? null, 'Whole again, it downloads');
        self::assertSame('<p>{name}</p>', $this->ownDownload($controller, $members)[0], 'And so does its own Download');
    }

    /**
     * A download a request left behind (it died before its finally) goes with its
     * upload when the sweep removes that, and keeps the upload while it's new.
     *
     * @runInSeparateProcess
     */
    public function testTheSweepRemovesADownloadLeftBehindWithItsUpload(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [self::F . 'members.php' => '<p>{name}</p>']);
        $old    = (string) $_SESSION['lstr_tpl_rescue_handle'];
        $cache  = $this->base . '/storage/cache/tpl_rescue_' . $old;
        $bundle = $cache . '.0123456789abcdef.zip';
        file_put_contents($bundle, 'left behind');
        $twoHoursAgo = time() - 2 * 3600 - 100;
        foreach (glob($cache . '*') ?: [] as $path) {
            touch($path, $twoHoursAgo);
        }
        $other = $this->base . '/storage/cache/tpl_rescue_' . $old . '.not-a-bundle.zip';
        file_put_contents($other, 'not ours');
        touch($other, $twoHoursAgo);

        // A new download, just made: the upload is still in use. Both of the sweep's
        // looks say so: the first, and the second with the lock held.
        $fresh = $cache . '.fedcba9876543210.zip';
        file_put_contents($fresh, 'being sent');
        $step = static function (string $method, mixed ...$args) use ($controller): mixed {
            $call = new \ReflectionMethod($controller, $method);
            $call->setAccessible(true);
            return $call->invoke($controller, ...$args);
        };
        self::assertNotContains($old, $step('tplRescueOldUploads', ''), 'The first look keeps it');
        $step('tplRescueRemoveOld', [$old]);
        self::assertFileExists($cache . '.json', 'The look with the lock held keeps it');
        $this->upload($controller, [self::F . 'members.php' => '<p>{name}</p>']);
        self::assertFileExists($cache . '.json', 'An upload with a new download is kept');

        unlink($fresh);
        $this->upload($controller, [self::F . 'members.php' => '<p>{name}</p>']);
        self::assertFileDoesNotExist($cache . '.json');
        self::assertFileDoesNotExist($bundle, 'The download it left behind goes with it');
        self::assertFileExists($other, 'A name that only looks like one is left');
    }

    /**
     * The ZIP that found the shared-message problem: 4,997 fanlisting folders whose
     * Success Messages are each made from the same three site-wide pages. The
     * download holds each original once and report.txt stays within its budget,
     * inside a modest memory limit.
     *
     * @runInSeparateProcess
     */
    public function testAThousandsOfFoldersDownloadStaysWithinMemoryAndItsBudget(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $message = str_repeat('Thank you so much for joining, it means a lot to the whole fanlisting. ', 400);
        $zipPath = $this->base . '/many-folders.zip';
        $zip     = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString(self::F . 'join.php', '<div>{if_success}<p>' . $message . '</p>{/if_success}{if_form}{form}{/if_form}</div>');
        $zip->addFromString(self::F . 'collective-stats.php', '<p>{owned_count}</p>');
        for ($i = 0; $i < 4997; $i++) {
            $zip->addFromString("fl{$i}/templates/update.php", '<div>{form}{if_pending}<p>Held for a look.</p>{/if_pending}</div>');
        }
        $zip->close();
        $this->uploadZip($controller, $zipPath);
        $this->submit($controller, [$this->rowOf(self::F . 'collective-stats.php')]);

        $before = memory_get_usage();
        [$bytes, $response] = $this->bundle($controller);
        self::assertNull($response->getRedirectUrl(), (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertLessThan(96 * 1024 * 1024, memory_get_peak_usage() - $before);

        $got = $this->filesIn($bytes);
        self::assertCount(4997 + 2, $got, 'Each folder\'s page once, the site\'s join.php once, and report.txt');
        self::assertLessThanOrEqual(16 * 1024 * 1024, strlen($got['report.txt']));
        self::assertStringContainsString('fl4996/templates/update.php', $got['report.txt']);
    }

    /** report.txt stops within its budget, saying the rest is on the report page. */
    public function testTheReportTextStopsWithinItsBudget(): void
    {
        $rows  = [];
        $lines = [];
        for ($i = 0; $i < 500; $i++) {
            $rows[$i]  = ['id' => $i, 'source_path' => 'fl' . $i . '/templates/members.php', 'level' => 'listing', 'folder' => 'fl' . $i, 'known' => true, 'manual_only_reason' => str_repeat('Long reason. ', 20)];
            $lines[]   = ['group' => 'copy', 'row' => $i, 'rejected' => null, 'part' => '', 'dest' => null, 'via' => null, 'files' => ['e' . $i]];
        }
        $imported = ['saved' => [], 'skipped' => [], 'pinned' => []];

        $whole = TemplateRescueReportText::write($rows, [], $lines, [], $imported, [], 10 * 1024 * 1024);
        self::assertStringContainsString('fl499/templates/members.php', $whole);
        self::assertStringNotContainsString('The rest didn\'t fit', $whole);

        $cut = TemplateRescueReportText::write($rows, [], $lines, [], $imported, [], 20000);
        self::assertLessThanOrEqual(20000, strlen($cut));
        self::assertStringEndsWith("...\nThe rest didn't fit in this file. It's on the report page while it lasts.\n", $cut);
        self::assertStringStartsWith(substr($cut, 0, strlen($cut) - 90), $whole, 'What fits is the same as the whole');
    }

    // -----------------------------------------------------------------------

    /**
     * The download as the report's link asks for it, and what it sent.
     *
     * @return array{0: string, 1: Response}
     */
    private function bundle(ImportController $controller, ?string $handle = null): array
    {
        $handle ??= (string) ($_SESSION['lstr_tpl_rescue_handle'] ?? '');
        ob_start();
        try {
            $response = $controller->templateBundle(new Request(['upload' => $handle], [], ['REQUEST_METHOD' => 'GET'], [], []), []);
        } finally {
            $bytes = (string) ob_get_clean();
        }

        return [$bytes, $response];
    }

    /**
     * One file's own Download, as its row's link asks for it, and what it sent.
     *
     * @return array{0: string, 1: Response}
     */
    private function ownDownload(ImportController $controller, int $row): array
    {
        ob_start();
        try {
            $response = $controller->templateDownload($this->downloadRequest(['id' => (string) $row]), []);
        } finally {
            $bytes = (string) ob_get_clean();
        }

        return [$bytes, $response];
    }

    /**
     * The files in a ZIP, by name.
     *
     * @return array<string, string>
     */
    private function filesIn(string $bytes): array
    {
        $path = $this->base . '/got.zip';
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true, 'It\'s a ZIP');
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return $files;
    }
}
