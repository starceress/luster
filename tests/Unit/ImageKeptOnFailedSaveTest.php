<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\CodesController;
use Luster\Controllers\Admin\JoinedController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Removing a joined listing's picture, deleting a joined listing, or deleting a
 * code used to delete the image file first and change the database after. When
 * the database change failed, the row still pointed at a file that was gone for
 * good. The row changes first now, and the file only goes once that worked and no
 * other row uses it (an import can give rows one shared file).
 *
 * Runs the real controllers in a Luster of its own, so nothing touches the real
 * public/uploads.
 */
final class ImageKeptOnFailedSaveTest extends TestCase
{
    private const BASE = 'https://luster.test';

    private string $root;
    private string $joinedDir;
    private string $codesDir;
    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1, 'lstr_admin_username' => 'admin'];

        $this->root      = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_img_kept_' . uniqid('', true);
        $this->joinedDir = $this->root . '/public/uploads/joined/';
        $this->codesDir  = $this->root . '/public/uploads/codes/';
        mkdir($this->joinedDir, 0777, true);
        mkdir($this->codesDir, 0777, true);

        $config = $this->root . '/app.php';
        file_put_contents($config, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => self::BASE], true) . ';');
        $this->app = new Application($this->root, $config);

        $this->pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);
        $this->pdo->quiet("CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (source, name), UNIQUE (source, slug))");
        $this->pdo->quiet("CREATE TABLE lstr_joined (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
            category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
            category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, description TEXT NULL, comments TEXT NULL,
            link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
            listed_status TEXT NOT NULL DEFAULT 'unchecked', listed_checked_at TEXT NULL, listed_members_url TEXT NULL)");
        $this->pdo->quiet("CREATE TABLE lstr_codes (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, name TEXT NULL, filename TEXT NOT NULL,
            width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0, size_id INTEGER NULL, donor_id INTEGER NULL,
            status TEXT NOT NULL DEFAULT 'approved', submitter_name TEXT NULL, submitter_email TEXT NULL, submitter_url TEXT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->quiet('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->quiet("CREATE TABLE lstr_activity_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL DEFAULT '',
            description TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->quiet("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            imagefile TEXT NULL, category_id INTEGER NULL, opened TEXT NULL, catid TEXT NOT NULL DEFAULT '',
            additional TEXT NOT NULL DEFAULT '', dbtable TEXT NOT NULL DEFAULT '')");
        $this->pdo->quiet("INSERT INTO owned (listingid, title, subject, dbtable) VALUES (7, 'Moon', 'Moon', 'moon')");

        // Two joined listings with a file each, and two sharing one, as an import can make them.
        $this->pdo->quiet("INSERT INTO lstr_joined (id, name, url, image) VALUES
            (1, 'Own', 'https://own.test/', 'jn_own.png'),
            (2, 'Shared A', 'https://a.test/', 'jn_shared.png'),
            (3, 'Shared B', 'https://b.test/', 'jn_shared.png')");
        file_put_contents($this->joinedDir . 'jn_own.png', 'own');
        file_put_contents($this->joinedDir . 'jn_shared.png', 'shared');

        $this->pdo->quiet("INSERT INTO lstr_codes (id, fanlisting_id, filename) VALUES
            (1, 7, 'code_own.png'), (2, 7, 'code_shared.png'), (3, 7, 'code_shared.png')");
        file_put_contents($this->codesDir . 'code_own.png', 'own');
        file_put_contents($this->codesDir . 'code_shared.png', 'shared');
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

    /** @param array<string, mixed> $body */
    private function post(array $body = []): Request
    {
        return new Request([], ['_csrf' => $this->app->getCSRF()->token()] + $body, [
            'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test',
        ], [], []);
    }

    private function joinedImage(int $id): ?string
    {
        $value = $this->pdo->query("SELECT image FROM lstr_joined WHERE id = {$id}")->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function joinedExists(int $id): bool
    {
        return $this->pdo->query("SELECT 1 FROM lstr_joined WHERE id = {$id}")->fetchColumn() !== false;
    }

    private function codeExists(int $id): bool
    {
        return $this->pdo->query("SELECT 1 FROM lstr_codes WHERE id = {$id}")->fetchColumn() !== false;
    }

    /** Runs $call and expects the injected database failure to reach the error handler. */
    private function expectFailure(callable $call): void
    {
        try {
            $call();
            self::fail('The failed database change should reach the error handler');
        } catch (\PDOException) {
        }
    }

    // --- Joined: Remove picture button

    public function testRemovingAJoinedPictureDeletesItsFile(): void
    {
        $response = (new JoinedController($this->app))->deleteImage($this->post(), ['id' => '1']);

        self::assertStringContainsString('"ok":true', $response->getBody());
        self::assertNull($this->joinedImage(1));
        self::assertFileDoesNotExist($this->joinedDir . 'jn_own.png');
    }

    public function testARemoveThatCantBeSavedKeepsTheJoinedPicture(): void
    {
        $this->pdo->failOn = '/UPDATE lstr_joined SET image/';

        $response = (new JoinedController($this->app))->deleteImage($this->post(), ['id' => '1']);

        self::assertStringContainsString('"ok":false', $response->getBody());
        self::assertSame('jn_own.png', $this->joinedImage(1));
        self::assertFileExists($this->joinedDir . 'jn_own.png');
    }

    public function testRemovingASharedJoinedPictureKeepsTheFileForTheOther(): void
    {
        (new JoinedController($this->app))->deleteImage($this->post(), ['id' => '2']);

        self::assertNull($this->joinedImage(2));
        self::assertSame('jn_shared.png', $this->joinedImage(3));
        self::assertFileExists($this->joinedDir . 'jn_shared.png');

        (new JoinedController($this->app))->deleteImage($this->post(), ['id' => '3']);
        self::assertFileDoesNotExist($this->joinedDir . 'jn_shared.png', 'the last one to let go deletes it');
    }

    // --- Joined: Edit form's Remove picture box

    public function testTheEditFormsRemoveDeletesTheFileOnceSaved(): void
    {
        (new JoinedController($this->app))->edit(
            $this->post(['name' => 'Own', 'url' => 'https://own.test/', 'status' => 'approved', 'delete_image' => '1']),
            ['id' => '1']
        );

        self::assertNull($this->joinedImage(1));
        self::assertFileDoesNotExist($this->joinedDir . 'jn_own.png');
    }

    public function testTheEditFormsRemoveThatCantBeSavedKeepsTheFile(): void
    {
        $this->pdo->failOn = '/^\s*UPDATE lstr_joined SET/';

        $this->expectFailure(fn() => (new JoinedController($this->app))->edit(
            $this->post(['name' => 'Own', 'url' => 'https://own.test/', 'status' => 'approved', 'delete_image' => '1']),
            ['id' => '1']
        ));

        self::assertSame('jn_own.png', $this->joinedImage(1));
        self::assertFileExists($this->joinedDir . 'jn_own.png');
    }

    // --- Joined: Edit form's new picture, which replaces the old one
    //
    // PHP only lets real form uploads through is_uploaded_file() and
    // move_uploaded_file(), so these run in a process of their own with stand-ins
    // for both in the controller's namespace, and LUSTER_BASE (where the joined
    // folder is made) pointing at this test's own Luster.

    private function standInUploads(): void
    {
        if (!defined('LUSTER_BASE')) {
            define('LUSTER_BASE', $this->root);
        }
        if (!function_exists('Luster\Controllers\Admin\move_uploaded_file')) {
            eval(<<<'PHP'
                namespace Luster\Controllers\Admin;
                function is_uploaded_file(string $f): bool { return is_file($f); }
                function move_uploaded_file(string $from, string $to): bool { return copy($from, $to); }
                PHP);
        }
    }

    /** A real 1x1 PNG as an upload, because its type is checked. @return array<string, mixed> */
    private function pngUpload(): array
    {
        $file = $this->root . '/upload.png';
        file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        return ['name' => 'button.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($file)];
    }

    private function editWithNewPicture(int $id, string $name, string $url): void
    {
        $request = new Request([], ['_csrf' => $this->app->getCSRF()->token(), 'name' => $name, 'url' => $url, 'status' => 'approved'], [
            'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test',
        ], ['image' => $this->pngUpload()], []);

        (new JoinedController($this->app))->edit($request, ['id' => (string) $id]);
    }

    /** The picture files in the joined folder, without the guard's .htaccess. @return list<string> */
    private function joinedFiles(): array
    {
        $files = array_map('basename', glob($this->joinedDir . '*') ?: []);
        sort($files);

        return $files;
    }

    /** @runInSeparateProcess */
    public function testANewPictureReplacesTheOldFileOnceSaved(): void
    {
        $this->standInUploads();

        $this->editWithNewPicture(1, 'Own', 'https://own.test/');

        $saved = (string) $this->joinedImage(1);
        self::assertMatchesRegularExpression('/^jn_.+\.png$/', $saved);
        self::assertNotSame('jn_own.png', $saved);
        self::assertFileExists($this->joinedDir . $saved);
        self::assertFileDoesNotExist($this->joinedDir . 'jn_own.png', 'the old picture goes once the row has the new one');
    }

    /** @runInSeparateProcess */
    public function testANewPictureKeepsAnOldFileAnotherRowStillUses(): void
    {
        $this->standInUploads();

        $this->editWithNewPicture(2, 'Shared A', 'https://a.test/');

        self::assertNotSame('jn_shared.png', $this->joinedImage(2));
        self::assertSame('jn_shared.png', $this->joinedImage(3));
        self::assertFileExists($this->joinedDir . 'jn_shared.png', 'Shared B still uses it');
    }

    /** @runInSeparateProcess */
    public function testANewPictureThatCantBeSavedKeepsTheOldOneAndDropsTheNewFile(): void
    {
        $this->standInUploads();
        $before = $this->joinedFiles();
        $this->pdo->failOn = '/^\s*UPDATE lstr_joined SET/';

        $this->expectFailure(fn() => $this->editWithNewPicture(1, 'Own', 'https://own.test/'));

        self::assertSame('jn_own.png', $this->joinedImage(1));
        self::assertFileExists($this->joinedDir . 'jn_own.png');
        self::assertSame($before, $this->joinedFiles(), 'the new file was taken away again');
    }

    // --- Joined: Delete, one and many

    public function testDeletingAJoinedListingDeletesItsOwnFileButNotASharedOne(): void
    {
        (new JoinedController($this->app))->delete($this->post(), ['id' => '1']);
        (new JoinedController($this->app))->delete($this->post(), ['id' => '2']);

        self::assertFalse($this->joinedExists(1));
        self::assertFalse($this->joinedExists(2));
        self::assertFileDoesNotExist($this->joinedDir . 'jn_own.png');
        self::assertFileExists($this->joinedDir . 'jn_shared.png', 'Shared B still uses it');
    }

    public function testADeleteThatFailsKeepsTheJoinedListingsFile(): void
    {
        $this->pdo->failOn = '/DELETE FROM lstr_joined/';

        $this->expectFailure(fn() => (new JoinedController($this->app))->delete($this->post(), ['id' => '1']));

        self::assertTrue($this->joinedExists(1));
        self::assertFileExists($this->joinedDir . 'jn_own.png');
    }

    public function testBulkDeleteKeepsASharedFileAndDeletesTheRest(): void
    {
        (new JoinedController($this->app))->bulkAction(
            $this->post(['bulk_action' => 'delete', 'ids' => ['1', '2']]),
            []
        );

        self::assertFalse($this->joinedExists(1));
        self::assertFalse($this->joinedExists(2));
        self::assertFileDoesNotExist($this->joinedDir . 'jn_own.png');
        self::assertFileExists($this->joinedDir . 'jn_shared.png');
    }

    public function testABulkDeleteThatFailsKeepsTheFiles(): void
    {
        $this->pdo->failOn = '/DELETE FROM lstr_joined/';

        $this->expectFailure(fn() => (new JoinedController($this->app))->bulkAction(
            $this->post(['bulk_action' => 'delete', 'ids' => ['1']]),
            []
        ));

        self::assertTrue($this->joinedExists(1));
        self::assertFileExists($this->joinedDir . 'jn_own.png');
    }

    // --- Codes: Delete, one and many

    public function testDeletingACodeDeletesItsOwnFileButNotASharedOne(): void
    {
        (new CodesController($this->app))->delete($this->post(), ['fid' => '7', 'id' => '1']);
        (new CodesController($this->app))->delete($this->post(), ['fid' => '7', 'id' => '2']);

        self::assertFalse($this->codeExists(1));
        self::assertFalse($this->codeExists(2));
        self::assertFileDoesNotExist($this->codesDir . 'code_own.png');
        self::assertFileExists($this->codesDir . 'code_shared.png', 'code 3 still uses it');
    }

    public function testACodeDeleteThatFailsKeepsTheFile(): void
    {
        $this->pdo->failOn = '/DELETE FROM lstr_codes/';

        $this->expectFailure(fn() => (new CodesController($this->app))->delete($this->post(), ['fid' => '7', 'id' => '1']));

        self::assertTrue($this->codeExists(1));
        self::assertFileExists($this->codesDir . 'code_own.png');
    }

    public function testBulkCodeDeleteKeepsASharedFileUntilTheLastOneGoes(): void
    {
        (new CodesController($this->app))->bulk(
            $this->post(['bulk_action' => 'delete', 'selected' => ['1', '2']]),
            ['fid' => '7']
        );

        self::assertFileDoesNotExist($this->codesDir . 'code_own.png');
        self::assertFileExists($this->codesDir . 'code_shared.png');

        (new CodesController($this->app))->bulk(
            $this->post(['bulk_action' => 'delete', 'selected' => ['3']]),
            ['fid' => '7']
        );
        self::assertFileDoesNotExist($this->codesDir . 'code_shared.png');
    }

    public function testABulkCodeDeleteThatFailsKeepsTheFile(): void
    {
        $this->pdo->failOn = '/DELETE FROM lstr_codes/';

        $this->expectFailure(fn() => (new CodesController($this->app))->bulk(
            $this->post(['bulk_action' => 'delete', 'selected' => ['1']]),
            ['fid' => '7']
        ));

        self::assertTrue($this->codeExists(1));
        self::assertFileExists($this->codesDir . 'code_own.png');
    }
}
