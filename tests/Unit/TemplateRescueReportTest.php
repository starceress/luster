<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Request;
use Luster\Import\TemplateRescueGroups;
use Luster\Tests\Unit\Support\RunsTemplateRescue;
use PHPUnit\Framework\TestCase;

/**
 * The report after a Fanatically template import (5C-3): kept with its upload for
 * an hour after the import, one import per upload, every file in it by what
 * happened to it, and the templates saved even when the report can't be.
 */
final class TemplateRescueReportTest extends TestCase
{
    use RunsTemplateRescue;

    private const F = 'fanatically/templates/display/';

    private const CODES_PAGE = '<div class="mine-codes"><p>Link back to <a href="{listing_url}">{subject}</a> at {title}.</p>{codes_list}{no_codes}{donation_button}{donation_form}</div>';
    private const AFF_PAGE   = '<section class="site">{affiliates}{apply_button}</section>';
    private const AFF_ITEM   = '<li class="mine">{affiliate_name}</li>';
    private const OWNED_ITEM = '<p class="row">{listing_subject}{if_current} ({member_count}){/if_current}</p>';

    /**
     * A line in every one of the report's groups: what came over, a listing's file
     * not saved because it's the same as the Global Template saved with it, a file
     * ready but not picked (and the other file at a place where one was picked), a
     * pin kept, and the preview's own lists below.
     *
     * @runInSeparateProcess
     */
    public function testEachFileIsInTheReportGroupThatSaysWhatHappened(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $sun        = $this->addListing('Sun', 'https://site.net/sun/');
        $star       = $this->addListing('Star', 'https://site.net/star/');
        $f          = self::F;
        $this->upload($controller, [
            $f . 'stats.php'                    => '<p>Site {title}</p>',
            'moon/templates/stats.php'          => '<p>Site {title}</p>',
            'sun/templates/stats.php'           => '<p>Sun {title}</p>',
            'sun2/templates/stats.php'          => '<p>Sun again {title}</p>',
            'star/templates/stats.php'          => '<div><?php echo "star"; ?></div>',
            $f . 'collective-stats.php'         => '<p>{owned_count}</p>',
            $f . 'members.php'                  => '<p>{name}</p>',
            'moon/templates/owned-listings.php' => '<p>Never read from here</p>',
            $f . 'kim.php'                      => '<p>Stock KIM</p>',
            'fanatically/admin/default-templates/display/kim.php' => '<p>Stock KIM</p>',
            $f . 'rules.php'                    => str_repeat('x', 600 * 1024),
        ]);
        $this->matchFolders($controller, ['moon' => $moon, 'sun' => $sun, 'sun2' => $sun, 'star' => $star]);

        $response = $this->submit($controller, [$this->rowOf($f . 'stats.php'), $this->rowOf('moon/templates/stats.php'), $this->rowOf('sun/templates/stats.php')]);
        self::assertStringEndsWith('/admin/import/fanatically/templates/report?upload=' . $_SESSION['lstr_tpl_rescue_handle'], (string) $response->getRedirectUrl());
        self::assertSame(
            'Imported 2 templates: Global Templates: Stats, Sun: Stats. Not saved: Moon: Stats, which came out the same as the Global Template you imported, for a listing with no template of its own. Kept Star: Stats looking the way it did, with a template of its own.',
            $_SESSION['lstr_flash_success'] ?? null,
        );
        self::assertFalse($this->listingTemplate($moon), 'Moon shows the Global Template');

        self::assertSame(['imported'], $this->groupsOf($controller, $f . 'stats.php', true));
        self::assertSame(['skipped'], $this->groupsOf($controller, 'moon/templates/stats.php', true));
        self::assertSame(['imported'], $this->groupsOf($controller, 'sun/templates/stats.php', true));
        self::assertSame(['ready'], $this->groupsOf($controller, 'sun2/templates/stats.php', true));
        self::assertSame(['ready'], $this->groupsOf($controller, $f . 'collective-stats.php', true));
        self::assertSame(['copy'], $this->groupsOf($controller, 'star/templates/stats.php', true));
        self::assertSame(['copy'], $this->groupsOf($controller, $f . 'members.php', true));
        self::assertSame(['unused'], $this->groupsOf($controller, 'moon/templates/owned-listings.php', true));
        // Fanatically's default kim.php, for each of the two KIM views it could go to (unit 6-7).
        self::assertSame(
            ['stock:collective_kim_list_grouped_template', 'stock:collective_kim_list_subject_template'],
            $this->groupsOf($controller, $f . 'kim.php', true),
        );

        $page     = $this->reportPage($controller)->getBody();
        $imported = $this->sectionOf($controller, 'Imported', $page);
        self::assertStringContainsString('Imported 2 templates', html_entity_decode($page, ENT_QUOTES), 'The import\'s line, once');
        foreach (['Global Templates: Stats', 'Sun: Stats', 'Moon: Stats', 'Kept Star: Stats looking the way it did'] as $said) {
            self::assertStringContainsString($said, $imported);
        }
        self::assertStringContainsString('Not saved: it came out the same as the Global Template you imported', $imported);
        $ready = $this->sectionOf($controller, 'Ready, not imported', $page);
        self::assertStringContainsString('sun2/templates/stats.php', $ready);
        self::assertStringContainsString('You picked sun/templates/stats.php here instead.', $ready);
        self::assertStringContainsString($f . 'collective-stats.php', $ready);
        self::assertStringContainsString('&id=' . $this->rowOf($f . 'collective-stats.php'), $ready, 'With its download');
        self::assertStringContainsString($f . 'members.php', $this->sectionOf($controller, 'Copy by hand', $page));
        self::assertStringContainsString('star/templates/stats.php', $this->sectionOf($controller, 'Copy by hand', $page));
        self::assertStringContainsString('moon/templates/owned-listings.php', $this->sectionOf($controller, 'Fanatically didn\'t use these', $page));
        self::assertStringContainsString($f . 'rules.php', $this->sectionOf($controller, 'Files Luster couldn\'t read', $page));
        self::assertStringContainsString($f . 'kim.php', (string) strstr(html_entity_decode($page, ENT_QUOTES), 'Fanatically\'s own defaults'));
        self::assertStringNotContainsString('name="pick[', $page, 'Nothing to import on the report');
    }

    /**
     * A Global Template still waiting for its folders when the import ran is listed
     * as waiting, with why, and so is the folder's own file that had nowhere to go.
     *
     * @runInSeparateProcess
     */
    public function testWhatWaitedForItsFoldersIsListedAsWaiting(): void
    {
        $controller = $this->makeController();
        $this->addListing('Moon', 'https://site.net/moon/');
        $f = self::F;
        $this->upload($controller, [
            $f . 'stats.php'            => '<p>Site {title}</p>',
            'moon/templates/stats.php'  => '<p>Moon {title}</p>',
            $f . 'collective-stats.php' => '<p>{owned_count}</p>',
        ]);
        self::assertStringContainsString('Match the folder above to import them.', $this->sectionOf($controller, 'Not matched to a listing'), 'The preview has the folder form');
        $this->submit($controller, [$this->rowOf($f . 'collective-stats.php')]);

        self::assertSame(['imported'], $this->groupsOf($controller, $f . 'collective-stats.php', true));
        self::assertSame(['waiting'], $this->groupsOf($controller, $f . 'stats.php', true));
        self::assertSame(['waiting'], $this->groupsOf($controller, 'moon/templates/stats.php', true));

        $page    = $this->reportPage($controller)->getBody();
        $waiting = $this->sectionOf($controller, 'Global Templates waiting for their folders', $page);
        self::assertStringContainsString('Global Templates: Stats', $waiting);
        self::assertStringContainsString('Save the folder matches first: 1 of your fanlisting folders has its own Stats', $waiting, 'Says why it waited');
        $notMatched = $this->sectionOf($controller, 'Not matched to a listing', $page);
        self::assertStringContainsString('moon/templates/stats.php', $notMatched);
        self::assertStringContainsString('Upload the ZIP again and match their folders to import them.', $notMatched, 'The report has no folder form to point at');
        self::assertStringNotContainsString('Match the folder above', $notMatched);
    }

    /**
     * Each place a part can go is its own outcome. A site-wide codes page, an
     * affiliates page and an email Fanatically sent for both can each go to their
     * Global Template (or email) and to the collective one; an owned-listing-item.php
     * carries both owned pages. Whatever was picked came over there only, the rest
     * is ready, not imported, and an affiliate-item.php only came over where its
     * page did. Then the other way round.
     *
     * @runInSeparateProcess
     */
    public function testEachPlaceAPartCanGoIsItsOwnOutcome(): void
    {
        $controller = $this->makeController();
        $f          = self::F;
        $files      = [
            $f . 'codes.php'                         => self::CODES_PAGE,
            $f . 'affiliates.php'                    => self::AFF_PAGE,
            $f . 'affiliate-item.php'                => self::AFF_ITEM,
            $f . 'owned-listing-item.php'            => self::OWNED_ITEM,
            'fanatically/templates/email/affiliate-approved.txt' => "You're in, {subject}!\n{owner_name}",
        ];
        // One place for each part, then each one's other place. The affiliates page is second in both.
        $one   = ['site:listing_default_codes_template', 'site:listing_default_affiliates_section_template', 'site:past_owned_template', 'email:-1:affiliate_approved'];
        $other = ['site:collective_codes_template', 'site:collective_affiliates_section_template', 'site:owned_template', 'email:0:affiliate_approved'];

        foreach ([[$one, $other], [$other, $one]] as [$picked, $notPicked]) {
            $this->upload($controller, $files);
            $before = $this->savedEverywhere($controller);
            $this->post($controller, $this->formForDestinations($controller, $picked));
            self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, (string) ($_SESSION['lstr_flash_error'] ?? ''));

            $lines = $this->assertTheReportIsWhatsSaved($controller, $before);
            $at    = array_column(array_filter($lines, static fn(array $l): bool => $l['dest'] !== null), 'group', 'dest');
            foreach ($picked as $dest) {
                self::assertSame('imported', $at[$dest] ?? null, $dest);
            }
            foreach ($notPicked as $dest) {
                self::assertSame('ready', $at[$dest] ?? null, $dest);
            }

            $item = 'e' . $this->rowOf($f . 'affiliate-item.php');
            $came = array_column(array_filter($lines, static fn(array $l): bool => $l['group'] === 'imported' && in_array($item, $l['files'], true)), 'dest');
            self::assertSame([$picked[1]], $came, 'The item came over where its affiliates page did, and only there');
        }
    }

    /**
     * A listing's file that comes out the same as the Global Template is only
     * skipped where the listing has no template of its own. Where it has one, it's
     * written, and the report says it came over.
     *
     * @runInSeparateProcess
     */
    public function testASameAsSiteWideFileWrittenOverTheListingsOwnTemplateCameOver(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, stats_template) VALUES (:id, :t)')->execute(['id' => $moon, 't' => '<p>Moon\'s own</p>']);
        $this->upload($controller, [self::F . 'stats.php' => '<p>Site {title}</p>', 'moon/templates/stats.php' => '<p>Site {title}</p>']);
        $this->matchFolders($controller, ['moon' => $moon]);
        $before = $this->savedEverywhere($controller);

        $this->submit($controller, [$this->rowOf(self::F . 'stats.php'), $this->rowOf('moon/templates/stats.php')]);

        self::assertSame('Imported 2 templates: Global Templates: Stats, Moon: Stats.', $_SESSION['lstr_flash_success'] ?? null);
        $this->assertTheReportIsWhatsSaved($controller, $before);
        self::assertSame(['imported'], $this->groupsOf($controller, 'moon/templates/stats.php', true));
    }

    /**
     * Fanatically's own download, imported with every file changed (and as it
     * comes, if anything there can come over): every part at every place is in one
     * line of the report, and what it says came over is what's really saved.
     *
     * @runInSeparateProcess
     */
    public function testTheReportOfFanaticallysDownloadIsWhatsReallySaved(): void
    {
        $source = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($source)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $controller = $this->makeController();
        self::assertTrue(copy($source, $this->base . '/fanatically.zip'));
        $this->uploadZip($controller, $this->base . '/fanatically.zip');
        $form = $this->formForEverything($controller);
        if ($form['pick'] !== []) {
            $before = $this->savedEverywhere($controller);
            $this->post($controller, $form);
            self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, (string) ($_SESSION['lstr_flash_error'] ?? ''));
            $this->assertTheReportIsWhatsSaved($controller, $before);
        }

        // Every display template and email changed, a line each.
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->base . '/fanatically.zip'));
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^(?:.*/)?templates/(?:display/[^/]+\.php|email/[^/]+\.txt)$#', $name) === 1 && !str_contains($name, 'default-templates')) {
                $zip->addFromString($name, rtrim((string) $zip->getFromIndex($i), "\r\n") . "\n<!-- changed " . $i . " --><p>Changed " . $i . "</p>\n");
            }
        }
        self::assertTrue($zip->close());
        $this->uploadZip($controller, $this->base . '/fanatically.zip');
        $form = $this->formForEverything($controller);
        self::assertNotSame([], $form['pick'], 'Changed files can come over');
        $before = $this->savedEverywhere($controller);
        $this->post($controller, $form);
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, (string) ($_SESSION['lstr_flash_error'] ?? ''));
        $lines = $this->assertTheReportIsWhatsSaved($controller, $before);
        self::assertSame(count($form['pick']), count(array_filter($lines, static fn(array $l): bool => $l['group'] === 'imported')));
    }

    /**
     * The report's downloads are the preview's: the same bytes for every file and
     * page, before the import and after it.
     *
     * @runInSeparateProcess
     */
    public function testTheReportsDownloadsAreThePreviewsDownloads(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $f          = self::F;
        $this->upload($controller, [
            $f . 'stats.php'              => '<p>Site {title}</p>',
            'moon/templates/join.php'     => '<form>{form}</form><p>Thanks for joining!</p>',
            $f . 'members.php'            => '<p>{name}</p>',
            $f . 'owned-listing-item.php' => self::OWNED_ITEM,
            $f . 'codes.php'              => self::CODES_PAGE,
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);

        // Every file, and each of its pages: what downloads, or why not.
        $downloads = function () use ($controller): array {
            $got = [];
            foreach ($this->meta()['rows'] as $row) {
                $dests = array_merge([''], array_keys((array) ($row['outputs'] ?? [])), isset($row['success']) ? ['success_template'] : []);
                foreach ($dests as $dest) {
                    unset($_SESSION['lstr_flash_error']);
                    ob_start();
                    $controller->templateDownload($this->downloadRequest(['id' => (string) $row['id']] + ($dest === '' ? [] : ['dest' => $dest])), []);
                    $got[$row['id'] . '|' . $dest] = [(string) ob_get_clean(), $_SESSION['lstr_flash_error'] ?? null];
                }
            }
            return $got;
        };
        $before = $downloads();
        self::assertNotSame([], array_filter($before, static fn(array $d): bool => $d[0] !== ''), 'Something downloads');

        $this->submit($controller, [$this->rowOf($f . 'stats.php')]);
        self::assertSame($before, $downloads());
    }

    /**
     * The report lasts an hour from the import, however old the upload was then,
     * and not after.
     *
     * @runInSeparateProcess
     */
    public function testTheReportLastsAnHourFromTheImport(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [self::F . 'collective-stats.php' => '<p>{owned_count}</p>']);
        $this->changeMeta(static fn(array $meta): array => ['created_at' => time() - 3500] + $meta);
        $this->submit($controller, [0]);

        $this->changeMeta(static fn(array $meta): array => ['created_at' => time() - 7200] + $meta);
        self::assertNull($this->reportPage($controller)->getRedirectUrl(), 'Past the upload\'s hour, the report is still there');
        $this->changeMeta(static function (array $meta): array {
            $meta['imported']['at'] = time() - 3700;
            return $meta;
        });
        $response = $this->reportPage($controller);
        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertStringContainsString('kept for an hour after the import', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION, 'The session forgets it');
    }

    /**
     * One import per upload: after it, the preview is its report, and the folder
     * form and the import form save nothing and send you there. The report is this
     * admin's only, and an upload not imported yet has none.
     *
     * @runInSeparateProcess
     */
    public function testAnImportedUploadSendsEveryStepToItsReport(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [self::F . 'collective-stats.php' => '<p>{owned_count}</p>', 'moon/templates/stats.php' => '<p>Moon {title}</p>']);
        $folders = $this->folderForm($this->previewPage($controller), ['moon' => $moon]);
        $form    = $this->formFor($controller, [$this->rowOf(self::F . 'collective-stats.php')]);
        $handle  = (string) $_SESSION['lstr_tpl_rescue_handle'];

        // Not imported yet: the report is the preview.
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $this->reportPage($controller)->getRedirectUrl());

        $this->post($controller, $form);
        $report = '/admin/import/fanatically/templates/report?upload=' . $handle;
        $this->pdo->statements = [];

        self::assertStringEndsWith($report, (string) $controller->templatePreview(new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []), [])->getRedirectUrl());

        unset($_SESSION['lstr_flash_error']);
        self::assertStringEndsWith($report, (string) $this->postFolders($controller, $folders)->getRedirectUrl());
        self::assertSame('Nothing was saved, because these templates were already imported. Upload the ZIP again to import more.', $_SESSION['lstr_flash_error'] ?? null);
        self::assertArrayNotHasKey('mapping', $this->meta(), 'The folder matches weren\'t saved');

        unset($_SESSION['lstr_flash_error']);
        self::assertStringEndsWith($report, (string) $this->post($controller, $form)->getRedirectUrl());
        self::assertSame('Nothing was imported, because these templates were already imported. Upload the ZIP again to import more.', $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame([], $this->pdo->statementsMatching('/lstr_site_settings|lstr_template_revisions/'), 'Nothing was written again');

        // Another admin.
        $_SESSION['lstr_admin_id'] = 2;
        unset($_SESSION['lstr_flash_error']);
        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $this->reportPage($controller, $handle)->getRedirectUrl());
        self::assertStringContainsString('does not belong', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    /**
     * An import's report names its upload: after another ZIP is uploaded, the first
     * one's report and its downloads are still its own, and the new one's preview
     * is the new one's.
     *
     * @runInSeparateProcess
     */
    public function testEachReportIsItsOwnUploadsAfterAnotherZipIsUploaded(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [self::F . 'collective-stats.php' => '<p>A {owned_count}</p>', self::F . 'members.php' => '<p>A {name}</p>']);
        $this->submit($controller, [$this->rowOf(self::F . 'collective-stats.php')]);
        $handleA  = (string) $_SESSION['lstr_tpl_rescue_handle'];
        $membersA = $this->rowOf(self::F . 'members.php');

        $this->upload($controller, [self::F . 'members.php' => '<p>B {name}</p>']);
        self::assertNotSame($handleA, $_SESSION['lstr_tpl_rescue_handle']);

        $report = $this->reportPage($controller, $handleA);
        self::assertNull($report->getRedirectUrl());
        self::assertStringContainsString('download?upload=' . $handleA . '&amp;id=' . $membersA, $report->getBody());
        ob_start();
        $controller->templateDownload(new Request(['upload' => $handleA, 'id' => (string) $membersA], [], ['REQUEST_METHOD' => 'GET'], [], []), []);
        self::assertSame('<p>A {name}</p>', (string) ob_get_clean());
        self::assertStringContainsString('download?upload=' . $_SESSION['lstr_tpl_rescue_handle'] . '&amp;id=0', $this->previewPage($controller));
    }

    /**
     * When the report can't be saved after the templates were, the owner is told
     * the templates were saved, and that the report couldn't be. Never "Nothing was
     * imported".
     *
     * @runInSeparateProcess
     */
    public function testTheTemplatesAreSavedEvenWhenTheReportIsnt(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [self::F . 'collective-stats.php' => '<p>{owned_count}</p>']);
        $form = $this->formFor($controller, [0]);
        // The report is written beside the preview, through a .tmp file: make that a folder.
        self::assertTrue(mkdir($this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.json.tmp'));

        set_error_handler(static fn(): bool => true, E_WARNING); // file_put_contents()'s warning; the failure is what's tested
        try {
            $response = $this->post($controller, $form);
        } finally {
            restore_error_handler();
        }

        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertSame('<p>{owned_active}</p>', $this->setting('collective_stats_template'));
        $said = (string) ($_SESSION['lstr_flash_success'] ?? '');
        self::assertStringStartsWith('Imported 1 template: Collective: Stats. Luster couldn\'t save the report of this import', $said);
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION);
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION, 'The session forgets the upload');
        self::assertArrayNotHasKey('imported', $this->onlyMeta(), 'The saved preview is as it was');
    }

    // -----------------------------------------------------------------------

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function changeMeta(callable $change): void
    {
        $path = $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.json';
        self::assertNotFalse(file_put_contents($path, json_encode($change($this->meta()), JSON_THROW_ON_ERROR)));
    }

    /**
     * The only saved preview there is, read by its file (the session may have
     * forgotten it).
     *
     * @return array<string, mixed>
     */
    private function onlyMeta(): array
    {
        $files = glob($this->base . '/storage/cache/tpl_rescue_*.json') ?: [];
        self::assertCount(1, $files);

        return json_decode((string) file_get_contents($files[0]), true, 512, JSON_THROW_ON_ERROR);
    }
}
