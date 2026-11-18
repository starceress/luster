<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Request;
use Luster\Tests\Unit\Support\RunsTemplateRescue;
use PHPUnit\Framework\TestCase;

/**
 * Template rescue uploads (5C-1): each download names its own upload, every
 * request using an upload holds its lock file shared, and only the sweep (or an
 * upload cleaning up after its own failed write) removes an upload's files, holding
 * that lock exclusively. So nothing a request is still reading is ever removed.
 */
final class TemplateRescueUploadsTest extends TestCase
{
    use RunsTemplateRescue;

    private const OLD = 2 * 3600 + 100;

    /**
     * A page left open while another ZIP is uploaded still downloads its own files:
     * every link names its upload, and that's the upload read, never the session's.
     *
     * @runInSeparateProcess
     */
    public function testEachDownloadLinkGivesItsOwnUploadsFile(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, ['moon/templates/stats.php' => '<p>Moon {title}</p>']);
        $handleA = (string) $_SESSION['lstr_tpl_rescue_handle'];
        $linkA   = $this->downloadLinkOn($this->previewPage($controller));
        self::assertSame($handleA, $linkA['upload']);

        $this->upload($controller, ['sun/templates/stats.php' => '<p>Sun {title}</p>']);
        $handleB = (string) $_SESSION['lstr_tpl_rescue_handle'];
        self::assertNotSame($handleA, $handleB);
        $linkB = $this->downloadLinkOn($this->previewPage($controller));
        self::assertSame($handleB, $linkB['upload']);

        self::assertSame(['<p>Moon {listing_title}</p>', null], $this->download($controller, $linkA), 'A\'s link still gives A\'s file');
        self::assertSame(['<p>Sun {listing_title}</p>', null], $this->download($controller, $linkB));
        self::assertSame($handleB, $_SESSION['lstr_tpl_rescue_handle'], 'Downloading from A doesn\'t change the session\'s upload');
    }

    /**
     * A download is refused unless the upload it names is this admin's, under an
     * hour old, and still has its files. A refused one removes nothing.
     *
     * @runInSeparateProcess
     */
    public function testADownloadIsRefusedUnlessItsUploadIsThisAdminsAndStillThere(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, ['moon/templates/stats.php' => '<p>Moon {title}</p>']);
        $handle = (string) $_SESSION['lstr_tpl_rescue_handle'];
        $cache  = $this->base . '/storage/cache/tpl_rescue_' . $handle;
        self::assertSame(['<p>Moon {listing_title}</p>', null], $this->download($controller, ['upload' => $handle, 'id' => '0']));

        foreach ([['id' => '0'], ['upload' => 'zz', 'id' => '0'], ['upload' => str_repeat('a', 32), 'id' => '0'], ['upload' => [$handle], 'id' => '0']] as $query) {
            [$body, $error] = $this->download($controller, $query);
            self::assertSame('', $body, json_encode($query));
            self::assertNotNull($error, json_encode($query));
        }

        $_SESSION['lstr_admin_id'] = 2;
        self::assertSame(['', 'Template rescue session does not belong to the current admin account.'], $this->download($controller, ['upload' => $handle, 'id' => '0']));
        $_SESSION['lstr_admin_id'] = 1;

        $this->rewriteMeta($handle, static fn(array $meta): array => ['created_at' => time() - 3601] + $meta);
        [$body, $error] = $this->download($controller, ['upload' => $handle, 'id' => '0']);
        self::assertSame('', $body);
        self::assertStringContainsString('has expired', (string) $error);
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION, 'The session forgets its upload once it\'s run out');
        foreach (['.json', '.entries', '.lock'] as $file) {
            self::assertFileExists($cache . $file, 'An expired upload is left for the sweep');
        }

        $this->rewriteMeta($handle, static fn(array $meta): array => ['created_at' => time()] + $meta);
        unlink($cache . '.entries');
        self::assertStringContainsString('has expired', (string) $this->download($controller, ['upload' => $handle, 'id' => '0'])[1]);

        // With its lock file gone (the sweep removed it), it's gone too.
        file_put_contents($cache . '.entries', '');
        unlink($cache . '.lock');
        self::assertStringContainsString('has expired', (string) $this->download($controller, ['upload' => $handle, 'id' => '0'])[1]);
    }

    /**
     * The review's case: a download begins just before an upload's hour runs out, and
     * another request arrives just after. That one is refused, and removes nothing,
     * so the first still has its files. The sweep leaves the upload while the first
     * holds its lock, however old its files are, and removes all of it once it's let
     * go.
     *
     * @runInSeparateProcess
     */
    public function testAnExpiredUploadIsRefusedButLeftForARequestStillReadingIt(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, ['templates/email/join.txt' => 'Dear {name},']);
        $handle = (string) $_SESSION['lstr_tpl_rescue_handle'];
        $cache  = $this->base . '/storage/cache/tpl_rescue_' . $handle;

        // The download that began first, still reading.
        $reader = fopen($cache . '.lock', 'rb');
        self::assertNotFalse($reader);
        self::assertTrue(flock($reader, LOCK_SH));

        $this->rewriteMeta($handle, static fn(array $meta): array => ['created_at' => time() - 3601] + $meta);
        $response = $controller->templatePreview(new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []), []);
        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertStringContainsString('has expired', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION);
        $files = [$cache . '.json', $cache . '.entries', $cache . '.lock'];
        foreach ($files as $file) {
            self::assertFileExists($file, 'Nothing is removed while the first request reads it');
        }

        // Hours later, still held: the sweep (run by the next upload) leaves it.
        foreach ($files as $file) {
            touch($file, time() - self::OLD);
        }
        $this->upload($controller, ['templates/email/update.txt' => 'Hi {name},']);
        foreach ($files as $file) {
            self::assertFileExists($file, 'The sweep never removes an upload a request holds');
        }

        // Let go: the next sweep removes every file of it, the lock file too.
        flock($reader, LOCK_UN);
        fclose($reader);
        $this->upload($controller, ['templates/email/update.txt' => 'Hello {name},']);
        foreach ($files as $file) {
            self::assertFileDoesNotExist($file);
        }
    }

    /**
     * The sweep removes an upload only when every one of its files is over two hours
     * old, including one from before uploads had lock files, and a texts file whose
     * preview is gone. It leaves the upload the session still names, fresh uploads,
     * one with any file still new, and anything named only like an upload's.
     *
     * @runInSeparateProcess
     */
    public function testTheSweepRemovesOnlyOldUploadsAndNothingElse(): void
    {
        $controller = $this->makeController();
        $cache      = $this->base . '/storage/cache/';
        $old        = time() - self::OLD;
        $make       = static function (string $name, ?int $written) use ($cache): string {
            file_put_contents($cache . $name, '{}');
            if ($written !== null) {
                touch($cache . $name, $written);
            }
            return $cache . $name;
        };
        $handle = static fn(string $c): string => str_repeat($c, 32);

        $this->upload($controller, ['templates/email/join.txt' => 'Dear {name},']);
        $fresh = $cache . 'tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'];

        $finished = [$make('tpl_rescue_' . $handle('1') . '.json', $old), $make('tpl_rescue_' . $handle('1') . '.entries', $old), $make('tpl_rescue_' . $handle('1') . '.lock', $old), $make('tpl_rescue_' . $handle('1') . '.json.tmp', $old)];
        $legacy   = [$make('tpl_rescue_' . $handle('2') . '.json', $old), $make('tpl_rescue_' . $handle('2') . '.entries', $old)];
        $orphan   = [$make('tpl_rescue_' . $handle('3') . '.entries', $old)];
        $oneNew   = [$make('tpl_rescue_' . $handle('4') . '.json', $old), $make('tpl_rescue_' . $handle('4') . '.entries', null), $make('tpl_rescue_' . $handle('4') . '.lock', $old)];
        $named    = [$make('tpl_rescue_' . $handle('5') . '.json', $old), $make('tpl_rescue_' . $handle('5') . '.entries', $old), $make('tpl_rescue_' . $handle('5') . '.lock', $old)];
        $lookLike = [
            $make('tpl_rescue_' . str_repeat('6', 31) . '.json', $old),
            $make('tpl_rescue_' . $handle('7') . '.json.bak', $old),
            $make('tpl_rescue_' . $handle('8') . '.zip', $old),
            $make('TPL_RESCUE_' . $handle('9') . '.json', $old),
            $make('other.json', $old),
        ];

        // The next upload, from a session that still names one of the old uploads.
        $_SESSION = ['lstr_admin_id' => 1, 'lstr_tpl_rescue_handle' => $handle('5')];
        $zipPath  = $this->base . '/next.zip';
        $zip      = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('templates/email/update.txt', 'Hi {name},');
        $zip->close();
        $file = ['name' => 'next.zip', 'type' => 'application/zip', 'tmp_name' => $zipPath, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($zipPath)];
        $controller->templateImport(new Request([], [], ['REQUEST_METHOD' => 'POST'], ['template_zip' => $file], []), []);
        self::assertNotSame($handle('5'), $_SESSION['lstr_tpl_rescue_handle'] ?? null, 'The upload went through');

        foreach (['.json', '.entries', '.lock'] as $ext) {
            self::assertFileExists($fresh . $ext, 'A fresh upload is kept');
        }
        foreach (array_merge($finished, $legacy, $orphan) as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertFileDoesNotExist($cache . 'tpl_rescue_' . $handle('2') . '.lock', 'An upload from before lock files leaves none behind');
        self::assertFileDoesNotExist($cache . 'tpl_rescue_' . $handle('3') . '.lock');
        foreach (array_merge($oneNew, $named, $lookLike) as $path) {
            self::assertFileExists($path);
        }
    }

    /**
     * The review's second case: the sweep's first look finds an upload old, and a
     * request saves its folder matches before the sweep holds its lock. That request
     * has let go of the lock by then, so the lock alone says nothing. Looked at again
     * with the lock held, the upload is new, so it stays, matches and all. Once it's
     * still old when looked at again, it goes.
     *
     * @runInSeparateProcess
     */
    public function testAnUploadWrittenBetweenTheFirstLookAndTheLockIsKept(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, ['moon/templates/stats.php' => '<p>Moon {title}</p>']);
        $handle = (string) $_SESSION['lstr_tpl_rescue_handle'];
        $cache  = $this->base . '/storage/cache/tpl_rescue_' . $handle;
        $files  = [$cache . '.json', $cache . '.entries', $cache . '.lock'];
        foreach ($files as $file) {
            touch($file, time() - self::OLD);
        }

        $firstLook = $this->callPrivate($controller, 'tplRescueOldUploads', '');
        self::assertSame([$handle], $firstLook);

        // Between the look and the lock, a real folder save.
        $this->matchFolders($controller, ['moon' => $moon]);
        self::assertSame('Folder matches saved: 1 of 1 folder will be imported.', $_SESSION['lstr_flash_success'] ?? null);

        $this->callPrivate($controller, 'tplRescueRemoveOld', $firstLook);
        foreach ($files as $file) {
            self::assertFileExists($file, 'An upload written since the first look is kept');
        }
        self::assertSame([$moon], $this->meta()['mapping']);

        // Still old when looked at again: removed.
        foreach ($files as $file) {
            touch($file, time() - self::OLD);
        }
        $this->callPrivate($controller, 'tplRescueRemoveOld', $firstLook);
        foreach ($files as $file) {
            self::assertFileDoesNotExist($file);
        }
    }

    /**
     * Only tplRescueRemoveUpload() removes an upload's files, and only the sweep
     * and an upload cleaning up after its own failed write call it. Everything else
     * in the template rescue steps refuses an upload it can't use and leaves it,
     * apart from a "Download everything" ZIP, which the request that built it
     * removes once it's sent.
     */
    public function testOnlyTheRemovalUnderTheExclusiveLockRemovesAnUploadsFiles(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/Admin/ImportController.php');
        $tokens = token_get_all($source);

        $unlinks        = [];
        $removers       = [];
        $bundleRemovers = [];
        $function       = '';
        $count    = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_FUNCTION) {
                // A named method; closures have none and stay inside theirs.
                for ($j = $i + 1; $j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE; $j++);
                if (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_STRING) {
                    $function = $tokens[$j][1];
                }
                continue;
            }
            if ($token[0] !== T_STRING) {
                continue;
            }
            $previous = $tokens[$i - 1] ?? null;
            if ($token[1] === 'unlink' && !(is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true))) {
                $unlinks[] = $function;
            }
            if ($token[1] === 'tplRescueRemoveUpload' && is_array($previous) && $previous[0] === T_OBJECT_OPERATOR) {
                $removers[] = $function;
            }
            if ($token[1] === 'tplRescueRemoveBundle' && is_array($previous) && $previous[0] === T_OBJECT_OPERATOR) {
                $bundleRemovers[] = $function;
            }
        }

        $templateRescue = array_values(array_filter(
            $unlinks,
            static fn(string $f): bool => stripos($f, 'tplrescue') !== false || str_starts_with($f, 'template'),
        ));
        self::assertNotSame([], $templateRescue, 'The scan finds the removal');
        self::assertSame([], array_values(array_diff($templateRescue, ['tplRescueRemoveUpload', 'saveTplRescueMeta', 'tplRescueRemoveBundle'])), 'Nothing else in the template rescue removes a file');
        $callers = array_values(array_unique($removers));
        sort($callers);
        self::assertSame(['templateImport', 'tplRescueRemoveOld'], $callers, 'Only the sweep and a failed upload remove one');
        // A "Download everything" ZIP is removed by the request that built it, in its
        // finally, and by nothing else (the sweep removes one a request left behind).
        self::assertSame(['tplRescueSendBundle'], array_values(array_unique($bundleRemovers)), 'Only the bundle\'s own send removes its file');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * The first Download link on a preview page, as its query.
     *
     * @return array{upload: string, id: string}
     */
    private function downloadLinkOn(string $page): array
    {
        self::assertSame(1, preg_match('~/download\?upload=([0-9a-f]{32})&amp;id=(\d+)"~', $page, $m), 'The page has a download link naming its upload');
        return ['upload' => $m[1], 'id' => $m[2]];
    }

    /**
     * What a download sends, and the error it sets (null when none).
     *
     * @param array<string, mixed> $query
     * @return array{0: string, 1: ?string}
     */
    private function download(\Luster\Controllers\Admin\ImportController $controller, array $query): array
    {
        unset($_SESSION['lstr_flash_error']);
        ob_start();
        $controller->templateDownload(new Request($query, [], ['REQUEST_METHOD' => 'GET'], [], []), []);
        return [(string) ob_get_clean(), $_SESSION['lstr_flash_error'] ?? null];
    }

    /** Calls one of the controller's private steps, to put something between two of them. */
    private function callPrivate(object $object, string $method, mixed ...$args): mixed
    {
        $step = new \ReflectionMethod($object, $method);
        $step->setAccessible(true);

        return $step->invoke($object, ...$args);
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function rewriteMeta(string $handle, callable $change): void
    {
        $path = $this->base . '/storage/cache/tpl_rescue_' . $handle . '.json';
        $meta = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        file_put_contents($path, json_encode($change($meta), JSON_THROW_ON_ERROR));
    }
}
