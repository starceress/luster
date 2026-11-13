<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyImportSource;
use Luster\Import\ImportResult;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically pictures, end to end (Phase 4A): each picture is found by its folder
 * in an uploaded ZIP, the Server Path or the site address, the right one goes to the
 * right record, and every picture that isn't copied says why.
 */
final class FanaticallyImagesTest extends TestCase
{
    use FanaticallyImportFixture;

    /** A real 1×1 PNG. Each picture below is this plus its own tail, so each has its own bytes. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** A public IP literal, so NetworkAddressGuard passes it without DNS; nothing is really fetched. */
    private const SITE = 'https://93.184.215.14/fan';

    private string $base = '';
    private string $publicDir = '';
    private string $siteDir = '';

    /** @var list<string> Every address the fake transfer was asked for, in order. */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->base      = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_fn_img_' . uniqid('', true);
        $this->publicDir = $this->base . DIRECTORY_SEPARATOR . 'public';
        $this->siteDir   = $this->base . DIRECTORY_SEPARATOR . 'site';
        mkdir($this->publicDir . '/uploads', 0777, true);
        mkdir($this->siteDir, 0777, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->base);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private static function picture(string $tail): string
    {
        return base64_decode(self::PNG) . $tail;
    }

    /** A Fanatically site with joined listings and wishes too. */
    private function site(): PDO
    {
        $src = $this->makeSource();
        $src->exec("CREATE TABLE joined (
            id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'current', image_file TEXT NOT NULL DEFAULT '', added_at TEXT NULL,
            category_id INTEGER NULL, link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL,
            link_redirect_url TEXT NOT NULL DEFAULT '')");
        $src->exec('CREATE TABLE joined_categories (joined_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $src->exec("CREATE TABLE wishlist (
            id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            category TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted',
            image_file TEXT NOT NULL DEFAULT '')");
        return $src;
    }

    private function luster(): PDO
    {
        $tgt = $this->makeOwnedTarget();
        $tgt->exec("CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $tgt->exec("CREATE TABLE lstr_joined (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
            category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
            category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL)");
        $tgt->exec("CREATE TABLE lstr_wishlist (
            id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', image TEXT NULL,
            category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted', description TEXT NULL, added_at TEXT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)");
        $tgt->exec("INSERT INTO lstr_addons (addon_key) VALUES ('wishlist')");
        return $tgt;
    }

    /** @param array<string, string> $files name → bytes */
    private function zip(array $files): string
    {
        $path = $this->base . DIRECTORY_SEPARATOR . uniqid('pictures_', true) . '.zip';
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();
        return $path;
    }

    /**
     * A fake web: address → bytes (200), 0 (no answer), or a status. Anything else is a 404.
     *
     * @param array<string, string|int> $web
     */
    private function web(array $web): callable
    {
        return function (array $request) use ($web): array {
            $this->requests[] = $request['url'];
            $answer = $web[$request['url']] ?? 404;
            return is_string($answer)
                ? ['code' => 200, 'location' => null, 'body' => $answer]
                : ['code' => $answer, 'location' => null, 'body' => ''];
        };
    }

    /** @param array<string, mixed> $options */
    private function import(PDO $src, PDO $tgt, array $options, ?callable $transfer = null): ImportResult
    {
        $adapter = new FanaticallyImportSource($this->publicDir, $transfer ?? $this->web([]));
        [$runLock, $addressLock] = $this->importLocks($tgt);
        $adapter->useLocks($runLock, $addressLock);

        return $runLock->run(fn(): ImportResult => $adapter->run($src, $tgt, $this->options($options)));
    }

    private function stored(string $folder, ?string $file): ?string
    {
        if ($file === null || $file === '') {
            return null;
        }
        $path = $this->publicDir . "/uploads/{$folder}/{$file}";
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /** @return list<string> */
    private static function notCopied(ImportResult $result): array
    {
        $lines = [];
        foreach ($result->imageRows as $row) {
            $lines = array_merge($lines, $row['missing_images'] ?? []);
        }
        return $lines;
    }

    private static function siteAddress(PDO $src, string $address): void
    {
        $src->prepare("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('site_url', ?)")->execute([$address]);
    }

    // ------------------------------------------------------------------
    // ZIP
    // ------------------------------------------------------------------

    public function testAZipAloneCopiesEveryKindOfPicture(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $src->exec("INSERT INTO affiliates (id, subject, url, image_file, listing_ids) VALUES (1, 'Friend', 'https://friend.test', 'images/affiliates/1/friend.png', '[1]')");
        $src->exec("INSERT INTO codes (id, listing_id, size_label, file_name) VALUES (1, 1, '88x31', 'sized.png'), (2, 1, '', 'nosize.png'), (3, 0, '50x50', 'collective.png')");
        $src->exec("INSERT INTO joined (id, subject, url, image_file) VALUES (1, 'Joined', 'https://joined.test', 'images/joined/j.png')");
        $src->exec("INSERT INTO wishlist (id, subject, url, image_file) VALUES (1, 'Wish', 'https://wish.test', 'images/wishlist/w.png')");
        $zip = $this->zip([
            'images/listings/moon.png'           => self::picture('moon'),
            'images/affiliates/1/friend.png'     => self::picture('friend'),
            'images/codes/1/88x31/sized.png'     => self::picture('sized'),
            'images/codes/1/other/nosize.png'    => self::picture('nosize'),
            'images/codes/0/50x50/collective.png' => self::picture('collective'),
            'images/joined/j.png'                => self::picture('joined'),
            'images/wishlist/w.png'              => self::picture('wish'),
        ]);
        $tgt = $this->luster();

        $result = $this->import($src, $tgt, [
            'import_listings' => '1', 'import_affiliates' => '1', 'import_codes' => '1', 'import_joined' => '1', 'import_wishlist' => '1',
            '_zip_path' => $zip,
        ]);

        self::assertSame([], self::notCopied($result));
        self::assertSame(self::picture('moon'), $this->stored('listings', $tgt->query('SELECT image FROM lstr_fanlisting_settings')->fetchColumn() ?: null));
        self::assertSame(self::picture('friend'), $this->stored('affiliates', $tgt->query('SELECT image FROM lstr_affiliates')->fetchColumn() ?: null));
        $codes = $tgt->query('SELECT import_source_file, filename FROM lstr_codes')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(self::picture('sized'), $this->stored('codes', $codes['sized.png'] ?? null));
        self::assertSame(self::picture('nosize'), $this->stored('codes', $codes['nosize.png'] ?? null), "A code with no size is in other/");
        self::assertSame(self::picture('collective'), $this->stored('codes', $codes['collective.png'] ?? null));
        self::assertSame(self::picture('joined'), $this->stored('joined', $tgt->query('SELECT image FROM lstr_joined')->fetchColumn() ?: null));
        self::assertSame(self::picture('wish'), $this->stored('wishlist', $tgt->query('SELECT image FROM lstr_wishlist')->fetchColumn() ?: null));
        self::assertSame([], $this->requests, 'A ZIP import never downloads');
    }

    public function testTwoListingsSameNamedButtonsEachGetTheirOwn(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $src->exec("INSERT INTO codes (id, listing_id, size_label, file_name) VALUES (1, 1, '50x50', 'button.png'), (2, 2, '50x50', 'button.png')");
        $zip = $this->zip([
            'mysite/images/codes/1/50x50/button.png' => self::picture('moon'),
            'mysite/images/codes/2/50x50/button.png' => self::picture('sun'),
        ]);
        $tgt = $this->luster();

        $this->import($src, $tgt, ['import_listings' => '1', 'import_codes' => '1', '_zip_path' => $zip]);

        $byListing = $tgt->query('SELECT o.title, c.filename FROM lstr_codes c JOIN owned o ON o.listingid = c.fanlisting_id')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(self::picture('moon'), $this->stored('codes', $byListing['Moon'] ?? null));
        self::assertSame(self::picture('sun'), $this->stored('codes', $byListing['Sun'] ?? null));
    }

    public function testEachPictureTheZipCantGiveIsListedWithWhy(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $this->addSourceListing($src, 3, 'Star', 'https://fans.test/star');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $src->exec("UPDATE listings SET image_file = 'images/listings/sun.png' WHERE id = 2");
        $src->exec("UPDATE listings SET image_file = 'https://93.184.215.14/star.png' WHERE id = 3");
        $src->exec("INSERT INTO affiliates (id, subject, url, image_file, listing_ids) VALUES (1, 'Friend', 'https://friend.test', 'button.png', '[1]')");
        $zip = $this->zip([
            'a/images/listings/sun.png'      => self::picture('one'),
            'b/images/listings/sun.png'      => self::picture('two'),
            'images/affiliates/9/button.png' => self::picture('not this one'),
            'images/listings/notes.txt'      => 'not a picture',
        ]);
        $tgt = $this->luster();

        $result = $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1', '_zip_path' => $zip]);

        self::assertSame([
            "Listing 'Moon': images/listings/moon.png wasn't found in the ZIP",
            "Listing 'Sun': images/listings/sun.png matches 2 different files in the ZIP, so Luster didn't guess",
            "Listing 'Star': https://93.184.215.14/star.png is on another website, and a ZIP import doesn't download",
            "Affiliate 'Friend': button.png wasn't found in the ZIP",
        ], self::notCopied($result));
        self::assertSame([], $this->requests);
        self::assertNull($tgt->query('SELECT image FROM lstr_affiliates')->fetchColumn(), "Another listing's button.png isn't borrowed");
        self::assertStringContainsString('run the import again', $result->imageRows[0]['missing_advice']);
        self::assertStringContainsString("  NOT COPIED: Listing 'Moon': images/listings/moon.png wasn't found in the ZIP", $result->toText());
    }

    public function testAZipLusterCanOnlyReadPartOfCopiesNothingAndSaysWhy(): void
    {
        // Two different moon.png, the second past the 20,000-file limit.
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $path = $this->base . DIRECTORY_SEPARATOR . 'many.zip';
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('images/listings/moon.png', self::picture('first'));
        for ($i = 1; $i < \Luster\Import\ZipImageIndex::MAX_ENTRIES; $i++) {
            $zip->addFromString("filler/{$i}.txt", '');
        }
        $zip->addFromString('old/images/listings/moon.png', self::picture('second'));
        $zip->close();
        $tgt = $this->luster();

        $preview = $this->previewRow($src, $tgt, $this->options(['import_listings' => '1', '_zip_path' => $path]), 'Owned Listings');
        $result  = $this->import($src, $tgt, ['import_listings' => '1', '_zip_path' => $path]);

        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn(), 'The listing itself is imported');
        self::assertNull($tgt->query('SELECT image FROM lstr_fanlisting_settings')->fetchColumn() ?: null, 'Neither picture is guessed');
        self::assertSame(["Listing 'Moon': images/listings/moon.png wasn't looked for: the ZIP can't be used, because it has more than 20,000 files, "
            . "and Luster won't match pictures from only part of a ZIP. Upload a ZIP of just your Fanatically images folder"], self::notCopied($result));
        self::assertContains("Pictures: 1 picture, but the ZIP can't be used, because it has more than 20,000 files, and Luster won't match pictures "
            . 'from only part of a ZIP. Upload a ZIP of just your Fanatically images folder.', $preview['warnings']);
    }

    public function testADeeplyNestedZipIsRefusedSafely(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $zip = $this->zip([str_repeat('a/', 20000) . 'x.png' => self::picture('deep'), 'images/listings/moon.png' => self::picture('moon')]);
        $tgt = $this->luster();

        $result = $this->import($src, $tgt, ['import_listings' => '1', '_zip_path' => $zip]);

        self::assertNull($tgt->query('SELECT image FROM lstr_fanlisting_settings')->fetchColumn() ?: null);
        self::assertStringContainsString('too long or too many folders deep', self::notCopied($result)[0]);
    }

    public function testAnUploadsFolderThatCantBeMadeDoesntStopTheImport(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $src->exec("INSERT INTO joined (id, subject, url, image_file) VALUES (1, 'Joined', 'https://joined.test', 'images/joined/j.png')");
        $zip = $this->zip(['images/listings/moon.png' => self::picture('moon'), 'images/joined/j.png' => self::picture('joined')]);
        // A file where the listings folder should be, so it can't be made.
        file_put_contents($this->publicDir . '/uploads/listings', 'in the way');
        $tgt = $this->luster();

        set_error_handler(static fn(): bool => true, E_WARNING); // mkdir()'s warning; the failure is what's tested
        try {
            $result = $this->import($src, $tgt, ['import_listings' => '1', 'import_joined' => '1', '_zip_path' => $zip]);
        } finally {
            restore_error_handler();
        }

        $lines = self::notCopied($result);
        self::assertCount(1, $lines);
        self::assertStringStartsWith("Listing 'Moon': images/listings/moon.png couldn't be copied: Failed to create upload directory", $lines[0]);
        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn());
        self::assertSame(self::picture('joined'), $this->stored('joined', $tgt->query('SELECT image FROM lstr_joined')->fetchColumn() ?: null),
            'The steps after it still ran, pictures included');
    }

    // ------------------------------------------------------------------
    // Server Path
    // ------------------------------------------------------------------

    public function testAPictureInFanaticallysMainFolderIsFoundInTheServerPath(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'button.png' WHERE id = 1");
        file_put_contents($this->siteDir . '/button.png', self::picture('root'));
        $tgt = $this->luster();

        $result = $this->import($src, $tgt, ['import_listings' => '1', 'image_path' => $this->siteDir]);

        self::assertSame([], self::notCopied($result));
        self::assertSame(self::picture('root'), $this->stored('listings', $tgt->query('SELECT image FROM lstr_fanlisting_settings')->fetchColumn() ?: null));
        self::assertSame([], $this->requests, 'Found on the server, so nothing was downloaded');
    }

    public function testAFileThatIsntAPictureIsSaidSo(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        mkdir($this->siteDir . '/images/listings', 0777, true);
        file_put_contents($this->siteDir . '/images/listings/moon.png', '<?php echo "hi";');

        $result = $this->import($src, $this->luster(), ['import_listings' => '1', 'image_path' => $this->siteDir]);

        self::assertSame(["Listing 'Moon': images/listings/moon.png isn't a JPG, PNG, GIF or WebP"], self::notCopied($result));
    }

    public function testALinkCantLeadOutOfTheServerPath(): void
    {
        $outside = $this->base . DIRECTORY_SEPARATOR . 'outside';
        mkdir($outside);
        file_put_contents($outside . '/moon.png', self::picture('outside'));
        mkdir($this->siteDir . '/images');
        $link = $this->siteDir . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'listings';
        if (PHP_OS_FAMILY === 'Windows') {
            // A symlink needs extra rights on Windows; a junction doesn't, and realpath() follows it the same way.
            exec('cmd /c mklink /J ' . escapeshellarg($link) . ' ' . escapeshellarg($outside), $out, $code);
            if ($code !== 0) {
                self::markTestSkipped("Couldn't make a junction here.");
            }
        } else {
            symlink($outside, $link);
        }
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $tgt = $this->luster();

        try {
            $result = $this->import($src, $tgt, ['import_listings' => '1', 'image_path' => $this->siteDir]);
        } finally {
            PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
        }

        self::assertNull($tgt->query('SELECT image FROM lstr_fanlisting_settings')->fetchColumn() ?: null, 'A file reached through a link out of the Server Path is never copied');
        self::assertCount(1, self::notCopied($result));
    }

    // ------------------------------------------------------------------
    // Downloads
    // ------------------------------------------------------------------

    public function testFanaticallysSavedSiteAddressIsUsedEvenWithASourceIdTyped(): void
    {
        $src = $this->site();
        self::siteAddress($src, self::SITE . '/');
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $tgt = $this->luster();
        self::assertSame('test-site', $this->options()->fnSourceId, 'The fixture types a Source ID');

        $this->import($src, $tgt, ['import_listings' => '1'], $this->web([self::SITE . '/images/listings/moon.png' => self::picture('moon')]));

        self::assertSame([self::SITE . '/images/listings/moon.png'], $this->requests);
        self::assertSame(self::picture('moon'), $this->stored('listings', $tgt->query('SELECT image FROM lstr_fanlisting_settings')->fetchColumn() ?: null));
    }

    public function testATypedLiveSiteUrlWins(): void
    {
        $src = $this->site();
        self::siteAddress($src, self::SITE);
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");

        $this->import($src, $this->luster(), ['import_listings' => '1', 'image_url' => 'https://1.1.1.1/old'],
            $this->web(['https://1.1.1.1/old/images/listings/moon.png' => self::picture('moon')]));

        self::assertSame(['https://1.1.1.1/old/images/listings/moon.png'], $this->requests);
    }

    public function testAFullAddressIsDownloadedAsItIs(): void
    {
        $src = $this->site();
        self::siteAddress($src, self::SITE);
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'https://1.1.1.1/pics/moon.png' WHERE id = 1");
        $tgt = $this->luster();

        $this->import($src, $tgt, ['import_listings' => '1'], $this->web(['https://1.1.1.1/pics/moon.png' => self::picture('moon')]));

        self::assertSame(['https://1.1.1.1/pics/moon.png'], $this->requests);
        self::assertSame(self::picture('moon'), $this->stored('listings', $tgt->query('SELECT image FROM lstr_fanlisting_settings')->fetchColumn() ?: null));
    }

    public function testAnAffiliatesPictureInTheMainFolderGetsTheLastTry(): void
    {
        $src = $this->site();
        self::siteAddress($src, self::SITE);
        foreach ([1 => 'Moon', 2 => 'Sun', 3 => 'Star'] as $id => $title) {
            $this->addSourceListing($src, $id, $title, 'https://fans.test/' . strtolower($title));
        }
        $src->exec("INSERT INTO affiliates (id, subject, url, image_file, listing_ids) VALUES (1, 'Friend', 'https://friend.test', 'button.png', '[1,2,3]')");
        $tgt = $this->luster();

        $result = $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1'],
            $this->web([self::SITE . '/button.png' => self::picture('root')]));

        self::assertSame([
            self::SITE . '/images/affiliates/1/button.png',
            self::SITE . '/images/affiliates/2/button.png',
            self::SITE . '/images/affiliates/3/button.png',
            self::SITE . '/button.png',
        ], $this->requests, 'Its folders first, then the address Fanatically shows, and no more than 4');
        self::assertSame([], self::notCopied($result));
        self::assertSame(self::picture('root'), $this->stored('affiliates', $tgt->query('SELECT image FROM lstr_affiliates')->fetchColumn() ?: null));
    }

    public function testABareAffiliateNameFindsItsListingsFolder(): void
    {
        $src = $this->site();
        self::siteAddress($src, self::SITE);
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("INSERT INTO affiliates (id, subject, url, image_file, listing_ids) VALUES (1, 'Friend', 'https://friend.test', 'button.png', '[1]')");
        $tgt = $this->luster();

        $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1'],
            $this->web([self::SITE . '/images/affiliates/1/button.png' => self::picture('folder')]));

        self::assertSame([self::SITE . '/images/affiliates/1/button.png'], $this->requests);
        self::assertSame(self::picture('folder'), $this->stored('affiliates', $tgt->query('SELECT image FROM lstr_affiliates')->fetchColumn() ?: null));
    }

    public function testACodeWithNoSizeIsTriedInOther(): void
    {
        $src = $this->site();
        self::siteAddress($src, self::SITE);
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("INSERT INTO codes (id, listing_id, size_label, file_name) VALUES (1, 1, '', 'c.png')");
        $tgt = $this->luster();

        $this->import($src, $tgt, ['import_listings' => '1', 'import_codes' => '1'],
            $this->web([self::SITE . '/images/codes/1/other/c.png' => self::picture('other')]));

        self::assertSame([self::SITE . '/images/codes/1/other/c.png'], $this->requests);
        self::assertSame(self::picture('other'), $this->stored('codes', $tgt->query('SELECT filename FROM lstr_codes')->fetchColumn() ?: null));
    }

    /** Joined listings 1..$count, each with images/joined/j{n}.png. */
    private function joinedSite(int $count): PDO
    {
        $src = $this->site();
        self::siteAddress($src, self::SITE);
        for ($n = 1; $n <= $count; $n++) {
            $src->exec("INSERT INTO joined (id, subject, url, image_file) VALUES ({$n}, 'J{$n}', 'https://j{$n}.test', 'images/joined/j{$n}.png')");
        }
        return $src;
    }

    public function testMissingPicturesDontStopAHealthySite(): void
    {
        $src = $this->joinedSite(4);
        $tgt = $this->luster();

        $result = $this->import($src, $tgt, ['import_joined' => '1'],
            $this->web([self::SITE . '/images/joined/j4.png' => self::picture('four')]));

        self::assertCount(3, self::notCopied($result));
        self::assertStringContainsString("wasn't found at 93.184.215.14", self::notCopied($result)[0]);
        self::assertSame(self::picture('four'), $this->stored('joined', $tgt->query("SELECT image FROM lstr_joined WHERE name = 'J4'")->fetchColumn() ?: null),
            'Three 404s in a row, and the fourth is still downloaded');
    }

    public function testASiteThatDoesntAnswerIsGivenUpOn(): void
    {
        $src = $this->joinedSite(5);

        $result = $this->import($src, $this->luster(), ['import_joined' => '1'], $this->web(array_fill_keys([
            self::SITE . '/images/joined/j1.png', self::SITE . '/images/joined/j2.png', self::SITE . '/images/joined/j3.png',
            self::SITE . '/images/joined/j4.png', self::SITE . '/images/joined/j5.png',
        ], 0)));

        self::assertCount(3, $this->requests, 'One try each for the first three, then none');
        $lines = self::notCopied($result);
        self::assertCount(5, $lines);
        self::assertStringContainsString("93.184.215.14 didn't answer", $lines[2]);
        self::assertStringContainsString('Luster stopped trying 93.184.215.14 after it didn\'t answer 3 times in a row', $lines[3]);
        self::assertStringContainsString('Luster stopped trying 93.184.215.14', $lines[4]);
    }

    public function testAnAnswerStartsTheCountAgain(): void
    {
        $src = $this->joinedSite(6);
        $tgt = $this->luster();

        // No answer twice, a 404, no answer twice: never three in a row.
        $this->import($src, $tgt, ['import_joined' => '1'], $this->web([
            self::SITE . '/images/joined/j1.png' => 0, self::SITE . '/images/joined/j2.png' => 0,
            self::SITE . '/images/joined/j4.png' => 0, self::SITE . '/images/joined/j5.png' => 0,
            self::SITE . '/images/joined/j6.png' => self::picture('six'),
        ]));

        self::assertSame(self::picture('six'), $this->stored('joined', $tgt->query("SELECT image FROM lstr_joined WHERE name = 'J6'")->fetchColumn() ?: null));
    }

    public function testATooBigDownloadIsntMistakenForNoAnswer(): void
    {
        $src = $this->joinedSite(4);
        $tooBig = static fn(): array => ['code' => 0, 'location' => null, 'body' => '', 'too_big' => true];
        $calls  = 0;
        $transfer = function (array $request) use (&$calls, $tooBig): array {
            $calls++;
            $this->requests[] = $request['url'];
            return str_ends_with($request['url'], '/j4.png')
                ? ['code' => 200, 'location' => null, 'body' => self::picture('four')]
                : $tooBig();
        };
        $tgt = $this->luster();

        $result = $this->import($src, $tgt, ['import_joined' => '1'], $transfer);

        self::assertStringContainsString('is over 10 MB', self::notCopied($result)[0]);
        self::assertSame(self::picture('four'), $this->stored('joined', $tgt->query("SELECT image FROM lstr_joined WHERE name = 'J4'")->fetchColumn() ?: null));
    }

    // ------------------------------------------------------------------
    // Preview
    // ------------------------------------------------------------------

    public function testThePreviewCountsTheZipsPicturesWithoutCopyingAny(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $src->exec("UPDATE listings SET image_file = 'images/listings/sun.png' WHERE id = 2");
        $zip = $this->zip(['images/listings/moon.png' => self::picture('moon')]);

        $row = $this->previewRow($src, $this->luster(), $this->options(['import_listings' => '1', '_zip_path' => $zip]), 'Owned Listings');

        self::assertContains("Pictures: 1 of 2 found in the ZIP. 1 wasn't found.", $row['warnings']);
        self::assertSame([], glob($this->publicDir . '/uploads/*/*') ?: []);
    }

    public function testThePreviewSaysWhereDownloadsWouldComeFrom(): void
    {
        $src = $this->site();
        self::siteAddress($src, self::SITE);
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");

        $row = $this->previewRow($src, $this->luster(), $this->options(['import_listings' => '1']), 'Owned Listings');

        self::assertContains("Pictures: 1 will be downloaded from 93.184.215.14 during the import (the preview doesn't download anything).", $row['warnings']);
    }
}
