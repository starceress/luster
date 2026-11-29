<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyImportSource;
use Luster\Import\ImportResult;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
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

    private function luster(?PDO $pdo = null): PDO
    {
        $tgt = $this->makeOwnedTarget($pdo);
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
        $tgt->exec("INSERT INTO lstr_addons (addon_key) VALUES ('Wishlist')");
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

        return $this->runLocked($adapter, $src, $tgt, $this->options($options));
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
        // The ZIP is the import page's, which keeps it for a while after the import (Unit 7-6a).
        self::assertFileExists($zip, 'the importer leaves the ZIP alone');
    }

    public function testAnImportRefusedBeforeItStartsLeavesTheZipAlone(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $zip = $this->zip(['images/listings/moon.png' => self::picture('moon')]);
        $tgt = $this->luster();
        $tgt->exec('DROP TABLE owned'); // not a Luster it can import into

        $result = $this->import($src, $tgt, ['import_listings' => '1', '_zip_path' => $zip]);

        self::assertSame(ImportResult::REFUSED, $result->stop);
        self::assertFileExists($zip, 'the import page keeps it for a while after the import (Unit 7-6a)');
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

    /** @return array<string, array{string, string}> What Fanatically saved, and the label the results give it. */
    public static function storedPictures(): array
    {
        return [
            'a Unix server path'            => ['/home/private-account/public_html/fan/images/hidden.png', '…/hidden.png'],
            'a Windows server path'         => ['C:/private-account/htdocs/fan/images/hidden.png', '…/hidden.png'],
            'a Windows path, backslashes'   => ['C:\\private-account\\htdocs\\fan\\images\\hidden.png', '…/hidden.png'],
            'a network share'               => ['\\\\fileserver\\private-account\\hidden.png', '…/hidden.png'],
            'a path that climbs out'        => ['../../private-account/hidden.png', '…/hidden.png'],
            'a file:// address'             => ['file:///home/private-account/hidden.png', '…/hidden.png'],
            'an address with a login'       => ['https://img-user:img-secret@93.184.215.14/private/hidden.png?token=private-token#frag', 'https://93.184.215.14/private/hidden.png'],
            'a protocol-relative address'   => ['//img-user:img-secret@cdn.example/hidden.png?token=private-token', '//cdn.example/hidden.png'],
            'file: with one slash'          => ['file:/home/private-account/hidden.png', '…/hidden.png'],
            'https:/ with a login'          => ['https:/img-user:img-secret@93.184.215.14/hidden.png?token=private-token', 'a web address, …/hidden.png'],
        ];
    }

    /** Parts of storedPictures()' values that must never be in the results. */
    private const PRIVATE_PARTS = ['private-account', 'img-user', 'img-secret', 'private-token', 'fileserver', '#frag', 'public_html'];

    #[\PHPUnit\Framework\Attributes\DataProvider('storedPictures')]
    public function testAPictureNamedByAFullPathOrAPrivateAddressIsShownSafely(string $stored, string $label): void
    {
        foreach (['a ZIP' => fn(): array => ['_zip_path' => $this->zip(['images/joined/other.png' => self::picture('x')])],
                  'a Server Path' => fn(): array => ['image_path' => $this->siteDir]] as $mode => $options) {
            $src = $this->site();
            $src->prepare("INSERT INTO joined (id, subject, url, image_file) VALUES (1, 'Joined', 'https://joined.test', ?)")->execute([$stored]);

            $result = $this->import($src, $this->luster(), ['import_joined' => '1'] + $options());
            $text   = $result->toText();

            foreach (self::PRIVATE_PARTS as $part) {
                self::assertStringNotContainsString($part, $text, "{$mode}: {$part}");
            }
            $lines = self::notCopied($result);
            self::assertCount(1, $lines, $mode);
            self::assertStringContainsString($label, $lines[0], $mode);
        }
    }

    public function testAVeryLongPictureNameIsCutInItsLine(): void
    {
        $name = 'images/joined/' . str_repeat('a', 300) . '.png';
        $src  = $this->site();
        $src->prepare("INSERT INTO joined (id, subject, url, image_file) VALUES (1, 'Joined', 'https://joined.test', ?)")->execute([$name]);

        $lines = self::notCopied($this->import($src, $this->luster(), ['import_joined' => '1', '_zip_path' => $this->zip(['images/joined/x.png' => self::picture('x')])]));

        self::assertCount(1, $lines);
        self::assertStringContainsString(mb_substr($name, 0, 119) . '…', $lines[0]);
        self::assertStringNotContainsString($name, $lines[0]);
    }

    public function testAPictureAddressKeepsItsLoginForTheDownloadItself(): void
    {
        // Only the label loses the private parts: the download still asks for the saved address.
        $src = $this->site();
        $src->exec("INSERT INTO joined (id, subject, url, image_file) VALUES (1, 'Joined', 'https://joined.test', 'https://img-user:img-secret@93.184.215.14/hidden.png?token=private-token')");

        $this->import($src, $this->luster(), ['import_joined' => '1']);

        self::assertContains('https://img-user:img-secret@93.184.215.14/hidden.png?token=private-token', $this->requests);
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
        self::assertStringStartsWith("Listing 'Moon': images/listings/moon.png couldn't be copied: Luster couldn't make its uploads/listings folder (an unexpected error; reference ", $lines[0]);
        self::assertStringNotContainsString(str_replace('\\', '/', $this->publicDir), str_replace('\\', '/', $lines[0]), "The folder's full server path isn't shown");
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
    // ------------------------------------------------------------------
    // Importing again (4B)
    // ------------------------------------------------------------------

    /** Moon with a picture, one of its codes, an affiliate on it, a joined listing and a wish, each with a picture. */
    private function siteWithEverything(): PDO
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $src->exec("INSERT INTO affiliates (id, subject, url, image_file, listing_ids) VALUES (1, 'Friend', 'https://friend.test', 'images/affiliates/1/friend.png', '[1]')");
        $src->exec("INSERT INTO codes (id, listing_id, size_label, file_name) VALUES (1, 1, '88x31', 'code.png')");
        $src->exec("INSERT INTO joined (id, subject, url, image_file) VALUES (1, 'Joined', 'https://joined.test', 'images/joined/j.png')");
        $src->exec("INSERT INTO wishlist (id, subject, url, image_file) VALUES (1, 'Wish', 'https://wish.test', 'images/wishlist/w.png')");
        return $src;
    }

    private const EVERYTHING = [
        'import_listings' => '1', 'import_affiliates' => '1', 'import_codes' => '1', 'import_joined' => '1', 'import_wishlist' => '1',
    ];

    /** The pictures siteWithEverything() names, as a ZIP of the images folder. */
    private function everythingZip(string $tail = ''): string
    {
        return $this->zip([
            'images/listings/moon.png'       => self::picture('moon' . $tail),
            'images/affiliates/1/friend.png' => self::picture('friend' . $tail),
            'images/codes/1/88x31/code.png'  => self::picture('code' . $tail),
            'images/joined/j.png'            => self::picture('joined' . $tail),
            'images/wishlist/w.png'          => self::picture('wish' . $tail),
        ]);
    }

    /** @return array<string, ?string> Each record's picture file name in Luster */
    private static function everyPicture(PDO $tgt): array
    {
        return [
            'listing'   => $tgt->query('SELECT image FROM lstr_fanlisting_settings')->fetchColumn() ?: null,
            'affiliate' => $tgt->query('SELECT image FROM lstr_affiliates')->fetchColumn() ?: null,
            'code'      => $tgt->query('SELECT filename FROM lstr_codes')->fetchColumn() ?: null,
            'joined'    => $tgt->query('SELECT image FROM lstr_joined')->fetchColumn() ?: null,
            'wish'      => $tgt->query('SELECT image FROM lstr_wishlist')->fetchColumn() ?: null,
        ];
    }

    /** @return array<string, ?string> The bytes behind each record's picture, null when there's no file */
    private function everyPictureBytes(PDO $tgt): array
    {
        $folders = ['listing' => 'listings', 'affiliate' => 'affiliates', 'code' => 'codes', 'joined' => 'joined', 'wish' => 'wishlist'];
        $bytes   = [];
        foreach (self::everyPicture($tgt) as $kind => $file) {
            $bytes[$kind] = $this->stored($folders[$kind], $file);
        }
        return $bytes;
    }

    /** @return list<string> Every file in this test's uploads folder (not .htaccess) */
    private function uploads(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->publicDir . '/uploads', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getFilename() !== '.htaccess') {
                $files[] = $file->getFilename();
            }
        }
        sort($files);
        return $files;
    }

    private static function sumOf(ImportResult $result, string $key): int
    {
        return (int) array_sum(array_column($result->imageRows, $key));
    }

    private const EVERY_KIND = ['listing', 'affiliate', 'code', 'joined', 'wish'];

    private static function expectedBytes(string $tail = ''): array
    {
        return [
            'listing' => self::picture('moon' . $tail), 'affiliate' => self::picture('friend' . $tail), 'code' => self::picture('code' . $tail),
            'joined'  => self::picture('joined' . $tail), 'wish' => self::picture('wish' . $tail),
        ];
    }

    public function testKeepExistingFillsInEveryMissingPictureAndNothingElse(): void
    {
        $src = $this->siteWithEverything();
        $tgt = $this->luster();

        // First without the pictures: everything's imported, no picture is.
        $first = $this->import($src, $tgt, self::EVERYTHING + ['_zip_path' => $this->zip(['readme.txt' => 'no pictures'])]);
        self::assertSame(array_fill_keys(self::EVERY_KIND, null), self::everyPicture($tgt), 'A new code with no picture has no file name');
        self::assertSame(5, $first->totalImagesFailed());
        $tgt->exec("UPDATE lstr_affiliates SET name = 'Renamed in Luster'");
        $tgt->exec("UPDATE owned SET title = 'Moon (mine)'");

        // Again with them, keeping what Luster has: only the pictures change.
        $again = $this->import($src, $tgt, self::EVERYTHING + ['_zip_path' => $this->everythingZip()]);

        self::assertSame(self::expectedBytes(), $this->everyPictureBytes($tgt));
        self::assertSame(5, $again->totalImagesCopied());
        self::assertSame('Renamed in Luster', $tgt->query('SELECT name FROM lstr_affiliates')->fetchColumn());
        self::assertSame('Moon (mine)', $tgt->query('SELECT title FROM owned')->fetchColumn());
        self::assertStringContainsString('Keep existing: it fills in the missing pictures', $first->imageRows[0]['missing_advice']);

        // And again: they're all there, so nothing is copied or looked for.
        $files = $this->uploads();
        $third = $this->import($src, $tgt, self::EVERYTHING + ['_zip_path' => $this->everythingZip('-changed')]);
        self::assertSame($files, $this->uploads());
        self::assertSame(self::expectedBytes(), $this->everyPictureBytes($tgt), 'Keep existing keeps a picture that is there');
        self::assertSame(5, self::sumOf($third, 'kept'));
    }

    public function testKeepExistingFillsInACodeWhoseFileIsMissing(): void
    {
        // As an import before this change left it: Fanatically's name, no file in Luster.
        $src = $this->siteWithEverything();
        $tgt = $this->luster();
        $this->import($src, $tgt, ['import_listings' => '1', 'import_codes' => '1', '_zip_path' => $this->zip(['x.txt' => ''])]);
        $tgt->exec("UPDATE lstr_codes SET filename = 'code.png'");

        $this->import($src, $tgt, ['import_listings' => '1', 'import_codes' => '1', '_zip_path' => $this->everythingZip()]);

        self::assertSame(self::picture('code'), $this->stored('codes', $tgt->query('SELECT filename FROM lstr_codes')->fetchColumn() ?: null));
    }

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['a ZIP' => ['zip'], 'the Server Path' => ['path'], 'downloads' => ['url']];
    }

    /** @dataProvider modes */
    public function testOverwriteTwiceStoresNoSecondCopy(string $mode): void
    {
        $src = $this->siteWithEverything();
        self::siteAddress($src, self::SITE);
        $files = [
            'images/listings/moon.png' => 'moon', 'images/affiliates/1/friend.png' => 'friend', 'images/codes/1/88x31/code.png' => 'code',
            'images/joined/j.png' => 'joined', 'images/wishlist/w.png' => 'wish',
        ];
        $web = [];
        foreach ($files as $path => $tail) {
            if ($mode === 'path') {
                if (!is_dir(dirname($this->siteDir . '/' . $path))) {
                    mkdir(dirname($this->siteDir . '/' . $path), 0777, true);
                }
                file_put_contents($this->siteDir . '/' . $path, self::picture($tail));
            }
            $web[self::SITE . '/' . $path] = self::picture($tail);
        }
        $options = self::EVERYTHING + ['conflict_strategy' => 'overwrite'] + match ($mode) {
            'zip'  => [],
            'path' => ['image_path' => $this->siteDir],
            'url'  => [],
        };
        $tgt = $this->luster();

        $this->import($src, $tgt, $options + ($mode === 'zip' ? ['_zip_path' => $this->everythingZip()] : []), $this->web($web));
        $files = $this->uploads();
        self::assertSame(self::expectedBytes(), $this->everyPictureBytes($tgt));

        $this->requests = [];
        $again = $this->import($src, $tgt, $options + ($mode === 'zip' ? ['_zip_path' => $this->everythingZip()] : []), $this->web($web));

        self::assertSame($files, $this->uploads(), 'No second copy');
        self::assertSame(0, $again->totalImagesCopied());
        self::assertSame(5, self::sumOf($again, 'already'));
        if ($mode === 'url') {
            self::assertCount(5, $this->requests, 'Downloaded to compare, and not kept');
        }
    }

    public function testOverwriteReplacesAPictureYouChangedNamesItAndLeavesYoursInUploads(): void
    {
        $src = $this->siteWithEverything();
        $tgt = $this->luster();
        $this->import($src, $tgt, self::EVERYTHING + ['_zip_path' => $this->everythingZip()]);
        file_put_contents($this->publicDir . '/uploads/listings/mine.png', self::picture('mine'));
        $tgt->exec("UPDATE lstr_fanlisting_settings SET image = 'mine.png'");

        $result = $this->import($src, $tgt, self::EVERYTHING + ['conflict_strategy' => 'overwrite', '_zip_path' => $this->everythingZip()]);

        self::assertSame(self::picture('moon'), $this->everyPictureBytes($tgt)['listing']);
        self::assertSame(["Listing 'Moon'"], array_merge(...array_column($result->imageRows, 'replaced_images')));
        self::assertSame(1, $result->totalImagesCopied(), 'Only the one that was different');
        self::assertFileExists($this->publicDir . '/uploads/listings/mine.png', 'The replaced file is left where it was');
    }

    public function testOverwriteNeverBlanksAPictureFanaticallyCantGive(): void
    {
        $src = $this->siteWithEverything();
        $tgt = $this->luster();
        $this->import($src, $tgt, self::EVERYTHING + ['_zip_path' => $this->everythingZip()]);
        $pictures = self::everyPicture($tgt);

        $result = $this->import($src, $tgt, self::EVERYTHING + ['conflict_strategy' => 'overwrite', '_zip_path' => $this->zip(['x.txt' => ''])]);

        self::assertSame($pictures, self::everyPicture($tgt));
        self::assertCount(5, self::notCopied($result));
    }

    public function testFilesAnEarlierImportSharedStaySafe(): void
    {
        // As the released importer left an affiliate on three listings: three rows, one file.
        $src = $this->site();
        foreach ([1 => 'Moon', 2 => 'Sun', 3 => 'Star'] as $id => $title) {
            $this->addSourceListing($src, $id, $title, 'https://fans.test/' . strtolower($title));
        }
        $src->exec("INSERT INTO affiliates (id, subject, url, image_file, listing_ids) VALUES (1, 'Friend', 'https://friend.test', 'images/affiliates/1/friend.png', '[1,2,3]')");
        $zip = fn(): string => $this->zip(['images/affiliates/1/friend.png' => self::picture('friend')]);
        $tgt = $this->luster();
        $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1', '_zip_path' => $zip()]);
        $tgt->exec('UPDATE lstr_affiliates SET image = (SELECT MIN(image) FROM lstr_affiliates)');
        $shared = (string) $tgt->query('SELECT MIN(image) FROM lstr_affiliates')->fetchColumn();
        self::assertSame(3, (int) $tgt->query("SELECT COUNT(*) FROM lstr_affiliates WHERE image = '{$shared}'")->fetchColumn(), 'Set up: three rows, one file');

        // Importing again leaves them sharing: the file is Fanatically's already.
        foreach (['skip', 'overwrite'] as $strategy) {
            $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1', 'conflict_strategy' => $strategy, '_zip_path' => $zip()]);
            self::assertSame([$shared], array_values(array_unique($tgt->query('SELECT image FROM lstr_affiliates')->fetchAll(PDO::FETCH_COLUMN))), $strategy);
        }

        // And removing one row's picture in the admin leaves the file for the others.
        $root = $this->base;
        file_put_contents($root . '/app.php', '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $app = new \Luster\Core\Application($root, $root . '/app.php');
        (new \ReflectionProperty(\Luster\Core\Database::class, 'pdo'))->setValue($app->getDatabase(), $tgt);
        $tgt->exec('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)');
        $sessionBefore = $_SESSION ?? null;
        $_SESSION      = ['lstr_admin_id' => 1];
        try {
            $first = (int) $tgt->query('SELECT MIN(id) FROM lstr_affiliates')->fetchColumn();
            (new \Luster\Controllers\Admin\AffiliateController($app))->deleteImage(
                new \Luster\Core\Request([], ['_csrf' => $app->getCSRF()->token()], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']),
                ['id' => (string) $first],
            );
        } finally {
            $_SESSION = $sessionBefore ?? [];
        }
        self::assertNull($tgt->query("SELECT image FROM lstr_affiliates WHERE id = {$first}")->fetchColumn());
        self::assertSame(self::picture('friend'), $this->stored('affiliates', $shared), 'Still there for the other two');
    }

    // ------------------------------------------------------------------
    // A save that fails (B3)
    // ------------------------------------------------------------------

    /** A Luster on a TracingPdo, and a site with one affiliate whose picture is in the ZIP. */
    private function affiliateSaveThatWillFail(): array
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("INSERT INTO affiliates (id, subject, url, image_file, listing_ids) VALUES (1, 'Friend', 'https://friend.test', 'images/affiliates/1/friend.png', '[1]')");
        $tgt = $this->luster($this->makeTracingPdo());
        $this->import($src, $tgt, ['import_listings' => '1']);
        file_put_contents($this->publicDir . '/uploads/keep-me.png', 'not the import\'s');

        return [$src, $tgt, $this->zip(['images/affiliates/1/friend.png' => self::picture('friend')])];
    }

    /** @return list<string> The import's own files in uploads/affiliates */
    private function affiliateFiles(): array
    {
        return array_map('basename', glob($this->publicDir . '/uploads/affiliates/fn_*') ?: []);
    }

    private const RECORD_INSERT = '/INSERT INTO `?lstr_import_records/';

    public function testAFileWhoseSaveWasUndoneIsDeleted(): void
    {
        [$src, $tgt, $zip] = $this->affiliateSaveThatWillFail();
        $tgt->failOn = self::RECORD_INSERT;

        $result = $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1', '_zip_path' => $zip]);

        self::assertSame(0, (int) $tgt->query('SELECT COUNT(*) FROM lstr_affiliates')->fetchColumn(), 'The writer undid the row');
        self::assertSame([], $this->affiliateFiles(), 'Nothing uses it, so it is gone');
        self::assertFileExists($this->publicDir . '/uploads/keep-me.png', 'Only that file');
        self::assertSame(0, $result->totalImagesCopied());
        self::assertStringContainsString("Affiliate 'Friend': its record wasn't saved", implode("\n", self::notCopied($result)));
    }

    public function testAFileARowStillNamesIsKept(): void
    {
        // Like MyISAM: the row stays after the rollback, and taking it out by hand fails (STOP).
        [$src, $tgt, $zip] = $this->affiliateSaveThatWillFail();
        $tgt->noTransactions = true;
        $tgt->failWhen       = static fn(string $sql): bool => preg_match(self::RECORD_INSERT, $sql) === 1 || str_contains($sql, 'DELETE FROM `lstr_affiliates`');

        $result = $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1', '_zip_path' => $zip]);
        $tgt->failWhen = null;

        $row = (string) $tgt->query('SELECT image FROM lstr_affiliates')->fetchColumn();
        self::assertSame([$row], $this->affiliateFiles(), 'The row that stayed still has its picture');
        self::assertStringContainsString("Kept {$row} in uploads/affiliates", implode("\n", array_merge(...array_column($result->imageRows, 'errors'))));
    }

    public function testAFileIsKeptWhenTheSaveIsLeftOpen(): void
    {
        [$src, $tgt, $zip] = $this->affiliateSaveThatWillFail();
        $tgt->failOn       = self::RECORD_INSERT;
        $tgt->failRollBack = true;

        $result = $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1', '_zip_path' => $zip]);

        $files = $this->affiliateFiles();
        self::assertCount(1, $files, 'No SQL may run, so it is kept');
        self::assertStringContainsString("Kept {$files[0]} in uploads/affiliates", implode("\n", array_merge(...array_column($result->imageRows, 'errors'))));
        self::assertSame([], $tgt->statementsMatching('/SELECT 1 FROM `lstr_affiliates` WHERE `image`/'), 'Not even the check');
    }

    public function testAFileIsKeptWhenTheCheckFails(): void
    {
        [$src, $tgt, $zip] = $this->affiliateSaveThatWillFail();
        $tgt->failWhen = static fn(string $sql): bool => preg_match(self::RECORD_INSERT, $sql) === 1 || str_contains($sql, 'SELECT 1 FROM `lstr_affiliates` WHERE `image`');

        $this->import($src, $tgt, ['import_listings' => '1', 'import_affiliates' => '1', '_zip_path' => $zip]);
        $tgt->failWhen = null;

        self::assertCount(1, $this->affiliateFiles());
    }

    public function testAListingPictureThatCantBeSavedIsListedAndItsFileRemoved(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $tgt = $this->luster($this->makeTracingPdo());
        $tgt->failOn = '/UPDATE `lstr_fanlisting_settings` SET `image`/';

        $result = $this->import($src, $tgt, ['import_listings' => '1', '_zip_path' => $this->zip(['images/listings/moon.png' => self::picture('moon')])]);

        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn(), 'The listing is still imported');
        self::assertSame([], glob($this->publicDir . '/uploads/listings/fn_*') ?: []);
        self::assertStringContainsString("Listing 'Moon': Luster couldn't save its picture", implode("\n", array_merge(...array_column($result->imageRows, 'errors'))));
        self::assertSame(0, $result->totalImagesCopied());
    }

    /** A site with one listing whose picture is moon.png, imported once into $tgt, whose settings row is then deleted. */
    private function listingWithNoSettingsRow(PDO $tgt): PDO
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("UPDATE listings SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $this->import($src, $tgt, ['import_listings' => '1']);
        $tgt->exec('DELETE FROM lstr_fanlisting_settings');
        self::assertSame('', (string) $src->query('SELECT description FROM listings')->fetchColumn(), 'Set up: no description to make the row with');

        return $src;
    }

    /** @return array<string, array{0: string}> */
    public static function strategies(): array
    {
        return ['Keep existing' => ['skip'], 'Overwrite' => ['overwrite']];
    }

    /** @dataProvider strategies */
    public function testAListingWithNoSettingsRowGetsOneForItsPicture(string $strategy): void
    {
        $tgt = $this->luster();
        $src = $this->listingWithNoSettingsRow($tgt);
        $tgt->exec("UPDATE owned SET title = 'Moon (mine)'");
        $listing = $tgt->query('SELECT * FROM owned')->fetch();

        $result = $this->import($src, $tgt, [
            'import_listings' => '1', 'conflict_strategy' => $strategy,
            '_zip_path' => $this->zip(['images/listings/moon.png' => self::picture('moon')]),
        ]);

        self::assertSame(self::picture('moon'), $this->everyPictureBytes($tgt)['listing']);
        self::assertSame(1, $result->totalImagesCopied());
        self::assertSame([], self::notCopied($result));
        self::assertSame([], array_merge(...array_column($result->imageRows, 'errors')));
        if ($strategy === 'skip') {
            self::assertEquals($listing, $tgt->query('SELECT * FROM owned')->fetch(), 'Nothing else about the listing changes');
            self::assertEquals(
                ['fanlisting_id' => 1, 'last_updated' => null, 'approved_by' => '', 'queue_updates' => 0, 'description' => null],
                $tgt->query('SELECT fanlisting_id, last_updated, approved_by, queue_updates, description FROM lstr_fanlisting_settings')->fetch(),
                'A row holding just the picture, with every other setting at its default',
            );
        }
    }

    public function testAListingDeletedDuringTheImportGetsNoSettingsRowBack(): void
    {
        $tgt = $this->luster($this->makeTracingPdo());
        $src = $this->listingWithNoSettingsRow($tgt);
        $tgt->beforeStatement = static function (string $sql) use ($tgt): void {
            if (str_contains($sql, 'UPDATE `lstr_fanlisting_settings` SET `image`')) {
                $tgt->quiet('DELETE FROM owned');
            }
        };

        $result = $this->import($src, $tgt, ['import_listings' => '1', '_zip_path' => $this->zip(['images/listings/moon.png' => self::picture('moon')])]);
        $tgt->beforeStatement = null;

        self::assertSame(0, (int) $tgt->query('SELECT COUNT(*) FROM lstr_fanlisting_settings')->fetchColumn());
        self::assertSame([], glob($this->publicDir . '/uploads/listings/fn_*') ?: [], 'Nothing uses it, so it is gone');
        self::assertStringContainsString("Listing 'Moon': Luster couldn't find its record to save the picture to.", implode("\n", array_merge(...array_column($result->imageRows, 'errors'))));
        self::assertSame(0, $result->totalImagesCopied());
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function codeKinds(): array
    {
        return ["a listing's code" => [1, "Code 'code.png'"], 'a collective code' => [0, "Collective code 'code.png'"]];
    }

    /**
     * A site with one code (a listing's, or a collective one with listing 0), imported
     * once with its picture into a Luster on a TracingPdo. Then each update of a code
     * deletes it just before it runs, the way it would be deleted in Luster during an
     * import: with a new file only ($withFile), or any update.
     *
     * @return array{0: PDO, 1: TracingPdo, 2: \Closure(string): string, 3: list<string>} source, Luster, ZIP of the picture plus a tail, uploads
     */
    private function codeDeletedDuringTheImport(int $listingId, bool $withFile): array
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $src->exec("INSERT INTO codes (id, listing_id, size_label, file_name) VALUES (1, {$listingId}, '88x31', 'code.png')");
        $zip = fn(string $tail): string => $this->zip(["images/codes/{$listingId}/88x31/code.png" => self::picture('code' . $tail)]);
        $tgt = $this->luster($this->makeTracingPdo());
        $this->import($src, $tgt, self::CODES + ['_zip_path' => $zip('')]);
        $files = $this->uploads();
        self::assertCount(1, $files, 'Set up: the code and its picture');

        $update = $withFile ? '/^\s*UPDATE lstr_codes SET .*\bfilename = :filename/s' : '/^\s*UPDATE lstr_codes SET /';
        $tgt->beforeStatement = static function (string $sql) use ($tgt, $update): void {
            if (preg_match($update, $sql) === 1) {
                $tgt->quiet('DELETE FROM lstr_codes');
            }
        };

        return [$src, $tgt, $zip, $files];
    }

    private const CODES = ['import_listings' => '1', 'import_codes' => '1'];

    /** @dataProvider codeKinds */
    public function testACodeDeletedBeforeOverwriteSavesItsNewPictureKeepsNoFile(int $listingId, string $label): void
    {
        [$src, $tgt, $zip, $files] = $this->codeDeletedDuringTheImport($listingId, true);

        // Fanatically's picture is different now, so Overwrite stores a new file.
        $result = $this->import($src, $tgt, self::CODES + ['conflict_strategy' => 'overwrite', '_zip_path' => $zip('-changed')]);
        $tgt->beforeStatement = null;

        self::assertSame($files, $this->uploads(), 'The new file is gone; the old one stays, as Overwrite always leaves it');
        self::assertSame(0, $result->totalImagesCopied());
        self::assertSame([], array_merge(...array_column($result->imageRows, 'replaced_images')));
        self::assertStringContainsString("{$label} (#1, 88x31): its record wasn't saved", implode("\n", self::notCopied($result)));
        $row = $this->resultRow($result, 'Codes');
        self::assertSame(0, $row['updated'], 'Not counted as updated');
        self::assertStringContainsString("{$label}: It was deleted from Luster during the import", implode("\n", $row['errors']));
    }

    /** @dataProvider codeKinds */
    public function testACodeDeletedBeforeOverwriteUpdatesItIsReportedNotCounted(int $listingId, string $label): void
    {
        [$src, $tgt, $zip, $files] = $this->codeDeletedDuringTheImport($listingId, false);

        // The same picture, so there's no new file: only the code's other values are saved.
        $result = $this->import($src, $tgt, self::CODES + ['conflict_strategy' => 'overwrite', '_zip_path' => $zip('')]);
        $tgt->beforeStatement = null;

        self::assertSame(1, self::sumOf($result, 'already'), 'Set up: no new file');
        self::assertSame($files, $this->uploads());
        $row = $this->resultRow($result, 'Codes');
        self::assertSame(0, $row['updated'], 'Not counted as updated');
        self::assertStringContainsString("{$label}: It was deleted from Luster during the import", implode("\n", $row['errors']));
        self::assertSame(0, (int) $tgt->query('SELECT COUNT(*) FROM lstr_codes')->fetchColumn(), 'Nothing brings it back during this import');
    }
}
