<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\AffiliateController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * An affiliate on several listings is one row per listing, and the Fanatically
 * import gave those rows one shared picture file. Removing or replacing the
 * picture on one of them must leave the file for the others: it's only deleted
 * once nothing else uses it, and never when Luster can't check.
 */
final class AffiliatePictureDeleteTest extends TestCase
{
    private const BASE = 'https://luster.test';

    private string $root;
    private string $folder;
    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        // A Luster of its own, so nothing touches the real public/uploads.
        $this->root   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_aff_pic_' . uniqid('', true);
        $this->folder = $this->root . '/public/uploads/affiliates/';
        mkdir($this->folder, 0777, true);

        $config = $this->root . '/app.php';
        file_put_contents($config, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => self::BASE], true) . ';');
        $this->app = new Application($this->root, $config);

        $this->pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);
        // Shaped like install/index.php's.
        $this->pdo->quiet("CREATE TABLE lstr_affiliates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL,
            name TEXT NOT NULL, url TEXT NOT NULL, email TEXT NULL, image TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0,
            active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', created_at TEXT NULL, updated_at TEXT NULL,
            link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
            reciprocal_status TEXT NOT NULL DEFAULT 'unchecked', reciprocal_checked_at TEXT NULL,
            pending INTEGER NOT NULL DEFAULT 0, application_message TEXT NULL)");
        $this->pdo->quiet('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)');
        $this->pdo->quiet('CREATE TABLE owned (listingid INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT \'\')');

        // One affiliate on three listings, sharing a file, as the import made them,
        // and one with a file of its own.
        foreach ([1 => 10, 2 => 11, 3 => 12] as $id => $listing) {
            $this->pdo->quiet("INSERT INTO lstr_affiliates (id, fanlisting_id, name, url, image)
                VALUES ({$id}, {$listing}, 'Sun', 'https://sun.test/', 'af_shared.png')");
        }
        $this->pdo->quiet("INSERT INTO lstr_affiliates (id, fanlisting_id, name, url, image) VALUES (4, 10, 'Moon', 'https://moon.test/', 'af_own.png')");
        file_put_contents($this->folder . 'af_shared.png', 'shared');
        file_put_contents($this->folder . 'af_own.png', 'own');
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
        self::removeTree($this->root);
    }

    private static function removeTree(string $path): void
    {
        foreach (glob($path . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $item) {
            is_dir($item) ? self::removeTree($item) : unlink($item);
        }
        rmdir($path);
    }

    private function controller(): AffiliateController
    {
        return new AffiliateController($this->app);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body = []): Request
    {
        return new Request([], ['_csrf' => $this->app->getCSRF()->token()] + $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    private function image(int $id): ?string
    {
        $value = $this->pdo->query("SELECT image FROM lstr_affiliates WHERE id = {$id}")->fetchColumn();

        return $value === null ? null : (string) $value;
    }

    public function testRemovingOneRowsPictureKeepsTheFileTheOthersUse(): void
    {
        $response = $this->controller()->deleteImage($this->post(), ['id' => '1']);

        self::assertStringContainsString('"ok":true', (string) $response->getBody());
        self::assertNull($this->image(1), 'This row let go of it');
        self::assertSame('af_shared.png', $this->image(2));
        self::assertSame('af_shared.png', $this->image(3));
        self::assertFileExists($this->folder . 'af_shared.png', 'The others still show it');
    }

    public function testTheLastRowToLetGoDeletesIt(): void
    {
        $this->controller()->deleteImage($this->post(), ['id' => '1']);
        $this->controller()->deleteImage($this->post(), ['id' => '2']);
        self::assertFileExists($this->folder . 'af_shared.png');

        $this->controller()->deleteImage($this->post(), ['id' => '3']);
        self::assertFileDoesNotExist($this->folder . 'af_shared.png');
    }

    public function testAFileOnlyOneAffiliateUsesIsDeletedAsBefore(): void
    {
        $this->controller()->deleteImage($this->post(), ['id' => '4']);

        self::assertNull($this->image(4));
        self::assertFileDoesNotExist($this->folder . 'af_own.png');
        self::assertFileExists($this->folder . 'af_shared.png');
    }

    public function testTheEditFormsRemovePictureKeepsASharedFile(): void
    {
        $response = $this->controller()->editAffiliate(
            $this->post(['name' => 'Sun', 'url' => 'https://sun.test/', 'delete_image' => '1', 'sort_order' => '1']),
            ['id' => '2']
        );

        self::assertSame(self::BASE . '/admin/affiliates', $response->getRedirectUrl());
        self::assertNull($this->image(2));
        self::assertSame('af_shared.png', $this->image(1));
        self::assertFileExists($this->folder . 'af_shared.png');

        // The edit form's own file, used by nobody else, still goes.
        $this->controller()->editAffiliate(
            $this->post(['name' => 'Moon', 'url' => 'https://moon.test/', 'delete_image' => '1', 'sort_order' => '1']),
            ['id' => '4']
        );
        self::assertFileDoesNotExist($this->folder . 'af_own.png');
    }

    public function testReplacingAPictureUsesTheSameCheck(): void
    {
        // A real upload can't be made from a test (move_uploaded_file()), so this
        // checks the replace path goes through the same helper the tests above cover.
        // The old file only goes once the row is saved with the new one; a save that
        // fails takes the new file away again instead.
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/Admin/AffiliateController.php');
        self::assertMatchesRegularExpression(
            '/move_uploaded_file\(\$pendingMove\[\'tmp\'\], \$dir \. \$pendingMove\[\'filename\'\]\).*?'
            . '\$image = \$pendingMove\[\'filename\'\];.*?'
            . '\$affiliateRepo->update\(\$id,.*?'
            . 'catch \(\\\\Throwable \$e\) \{.*?\$this->deleteImageFileUnlessShared\(\$pendingMove\[\'filename\'\], \$id\);.*?throw \$e;.*?'
            . 'if \(\$oldImage !== \'\' && \$oldImage !== \$image\) \{\s+\$this->deleteImageFileUnlessShared\(\$oldImage, \$id\);/s',
            $source
        );
        // The helper's is the only delete in the controller, so none skips the check.
        self::assertSame(1, preg_match_all('/\bunlink\(/', $source));
        self::assertMatchesRegularExpression('/function deleteImageFileUnlessShared\(.*?imageUsedByAnother.*?unlink\(\$path\);\s+\}/s', $source);
    }

    // --- Edit form's new picture, which replaces the old one
    //
    // PHP only lets real form uploads through is_uploaded_file() and
    // move_uploaded_file(), so these run in a process of their own with stand-ins
    // for both in the controller's namespace.

    private static function standInUploads(): void
    {
        if (!function_exists('Luster\Controllers\Admin\move_uploaded_file')) {
            eval(<<<'PHP'
                namespace Luster\Controllers\Admin;
                function is_uploaded_file(string $f): bool { return is_file($f); }
                function move_uploaded_file(string $from, string $to): bool { return copy($from, $to); }
                PHP);
        }
    }

    private function editWithNewPicture(int $id, string $name, string $url): void
    {
        // A real 1x1 PNG, because its type and size are both checked.
        $file = $this->root . '/upload.png';
        file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        $request = new Request([], ['_csrf' => $this->app->getCSRF()->token(), 'name' => $name, 'url' => $url, 'sort_order' => '1'], [
            'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1',
        ], ['image' => ['name' => 'button.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($file)]], []);

        $this->controller()->editAffiliate($request, ['id' => (string) $id]);
    }

    /** The picture files in the affiliates folder, without the guard's .htaccess. @return list<string> */
    private function pictureFiles(): array
    {
        $files = array_map('basename', glob($this->folder . '*') ?: []);
        sort($files);

        return $files;
    }

    /** @runInSeparateProcess */
    public function testANewPictureReplacesTheOldFileOnceSaved(): void
    {
        self::standInUploads();

        $this->editWithNewPicture(4, 'Moon', 'https://moon.test/');

        $saved = (string) $this->image(4);
        self::assertMatchesRegularExpression('/^af_[0-9a-f]{16}\.png$/', $saved);
        self::assertFileExists($this->folder . $saved);
        self::assertFileDoesNotExist($this->folder . 'af_own.png', 'the old picture goes once the row has the new one');
        self::assertFileExists($this->folder . '.htaccess', 'the folder has the shared guard');
    }

    /** @runInSeparateProcess */
    public function testANewPictureKeepsAnOldFileTheOthersStillUse(): void
    {
        self::standInUploads();

        $this->editWithNewPicture(2, 'Sun', 'https://sun.test/');

        self::assertNotSame('af_shared.png', $this->image(2));
        self::assertSame('af_shared.png', $this->image(1));
        self::assertFileExists($this->folder . 'af_shared.png');
    }

    /** @runInSeparateProcess */
    public function testANewPictureThatCantBeSavedKeepsTheOldOneAndDropsTheNewFile(): void
    {
        self::standInUploads();
        $before = $this->pictureFiles();
        $this->pdo->failOn = '/^\s*UPDATE lstr_affiliates/';

        try {
            $this->editWithNewPicture(4, 'Moon', 'https://moon.test/');
            self::fail('The failed save should reach the error handler');
        } catch (\PDOException) {
        }

        self::assertSame('af_own.png', $this->image(4));
        self::assertFileExists($this->folder . 'af_own.png');
        self::assertSame($before, $this->pictureFiles(), 'the new file was taken away again');
    }

    public function testARemoveThatCantBeSavedKeepsTheFile(): void
    {
        $this->pdo->failOn = '/UPDATE lstr_affiliates SET image/';

        $response = $this->controller()->deleteImage($this->post(), ['id' => '4']);

        self::assertStringContainsString('"ok":false', (string) $response->getBody());
        self::assertSame('af_own.png', $this->image(4), 'The row still has it');
        self::assertFileExists($this->folder . 'af_own.png', 'So the file stays');
    }

    public function testTheEditFormsRemoveThatCantBeSavedKeepsTheFile(): void
    {
        $this->pdo->failOn = '/^\s*UPDATE lstr_affiliates/';

        try {
            $this->controller()->editAffiliate(
                $this->post(['name' => 'Moon', 'url' => 'https://moon.test/', 'delete_image' => '1', 'sort_order' => '1']),
                ['id' => '4']
            );
            self::fail('The failed save should reach the error handler');
        } catch (\PDOException) {
        }

        self::assertSame('af_own.png', $this->image(4));
        self::assertFileExists($this->folder . 'af_own.png');
    }

    public function testWhenLusterCantCheckTheFileStays(): void
    {
        $this->pdo->failOn = '/SELECT 1 FROM lstr_affiliates WHERE image/';

        $this->controller()->deleteImage($this->post(), ['id' => '4']);

        self::assertNull($this->image(4), 'The row still lets go of it');
        self::assertFileExists($this->folder . 'af_own.png', "Not deleted when Luster couldn't check");
    }

    public function testOnlyAPlainFileNameInTheFolderIsEverDeleted(): void
    {
        file_put_contents($this->root . '/public/uploads/outside.png', 'outside');
        $this->pdo->quiet("UPDATE lstr_affiliates SET image = '../outside.png' WHERE id = 4");
        $this->controller()->deleteImage($this->post(), ['id' => '4']);
        self::assertFileExists($this->root . '/public/uploads/outside.png');

        file_put_contents($this->folder . '.htaccess', 'Require all denied');
        $this->pdo->quiet("UPDATE lstr_affiliates SET image = '.htaccess' WHERE id = 4");
        $this->controller()->deleteImage($this->post(), ['id' => '4']);
        self::assertFileExists($this->folder . '.htaccess');
    }
}
