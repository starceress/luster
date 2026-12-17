<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\CodesController;
use Luster\Controllers\Admin\GlobalCodesController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Support\CodeTextLimits;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The admin code forms refuse text longer than its column, before they write anything.
 * Without this, a strict server shows an error page (after any earlier step of the
 * same save has already gone through), and a loose one cuts the text short.
 */
final class CodeTextLimitsTest extends TestCase
{
    private string $cfgPath = '';

    private TracingPdo $pdo;

    private Application $app;

    protected function setUp(): void
    {
        $this->cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_code_limits_' . uniqid('', true) . '.php';
        file_put_contents($this->cfgPath, '<?php return ' . var_export(['app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $this->cfgPath);

        $this->pdo = TracingPdo::memory();
        $this->pdo->exec("CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '',
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL)");
        $this->pdo->exec("INSERT INTO owned (listingid, title, dbtable) VALUES (1, 'Moon', 'moon')");
        $this->pdo->exec("CREATE TABLE lstr_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL,
            name TEXT NULL, filename TEXT NOT NULL, width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0,
            size_id INTEGER NULL, donor_id INTEGER NULL, status TEXT NOT NULL DEFAULT 'approved',
            submitter_name TEXT NULL, submitter_email TEXT NULL, submitter_url TEXT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO lstr_codes (id, fanlisting_id, name, filename, status) VALUES (1, 1, 'Old label', 'c_1.png', 'approved')");
        $this->pdo->exec("INSERT INTO lstr_codes (id, fanlisting_id, name, filename, status) VALUES (2, NULL, 'Old collective', 'c_2.png', 'pending')");
        $this->pdo->exec('CREATE TABLE lstr_code_sizes (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
            label TEXT NOT NULL, width INTEGER NULL, height INTEGER NULL, sort_order INTEGER NOT NULL DEFAULT 0)');
        $this->pdo->exec("INSERT INTO lstr_code_sizes (id, fanlisting_id, label) VALUES (1, 1, 'Old size')");
        $this->pdo->exec('CREATE TABLE lstr_code_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
            name TEXT NOT NULL, parent_id INTEGER NULL, sort_order INTEGER NOT NULL DEFAULT 0)');
        $this->pdo->exec("INSERT INTO lstr_code_categories (id, fanlisting_id, name) VALUES (1, 1, 'Old category')");
        $this->pdo->exec('CREATE TABLE lstr_code_category_map (code_id INTEGER NOT NULL, category_id INTEGER NOT NULL,
            PRIMARY KEY (code_id, category_id))');
        $this->pdo->exec('CREATE TABLE lstr_code_donors (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
            name TEXT NOT NULL, email TEXT NULL, url TEXT NULL)');
        $this->pdo->exec("INSERT INTO lstr_code_donors (id, fanlisting_id, name) VALUES (1, 1, 'Old donor')");
        $this->pdo->exec("CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");

        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->app->getDatabase(), $this->pdo);

        $_SESSION = ['lstr_admin_id' => 1];
        $_FILES   = [];
    }

    protected function tearDown(): void
    {
        if ($this->cfgPath !== '' && is_file($this->cfgPath)) {
            unlink($this->cfgPath);
        }
        $_SESSION = [];
    }

    // -----------------------------------------------------------------------
    // The check itself
    // -----------------------------------------------------------------------

    public function testItCountsCharactersNotBytes(): void
    {
        // A utf8mb4 VARCHAR(150) holds 150 characters however many bytes they take.
        self::assertNull(CodeTextLimits::problem(['A label' => [str_repeat('é', 150), 150]]));
        self::assertNull(CodeTextLimits::problem(['A label' => [str_repeat('🌙', 150), 150]]));
        self::assertSame(
            'A label can be up to 150 characters, so nothing was saved.',
            CodeTextLimits::problem(['A label' => [str_repeat('🌙', 151), 150]]),
        );
    }

    public function testItNamesTheFirstValueThatsTooLong(): void
    {
        self::assertSame(
            'A donor email can be up to 255 characters, so nothing was saved.',
            CodeTextLimits::problem([
                'A donor name'  => ['Fits', 150],
                'A donor email' => [str_repeat('e', 256), 255],
                'A donor URL'   => [str_repeat('u', 501), 500],
            ]),
        );
        self::assertNull(CodeTextLimits::problem([]));
    }

    public function testTheLimitsMatchTheInstallersColumns(): void
    {
        $install = (string) file_get_contents(dirname(__DIR__, 2) . '/install/index.php');
        $widths  = [
            ['lstr_codes', 'name', CodeTextLimits::LABEL],
            ['lstr_codes', 'submitter_name', CodeTextLimits::PERSON_NAME],
            ['lstr_codes', 'submitter_email', CodeTextLimits::EMAIL],
            ['lstr_codes', 'submitter_url', CodeTextLimits::SUBMITTER_URL],
            ['lstr_code_donors', 'name', CodeTextLimits::PERSON_NAME],
            ['lstr_code_donors', 'email', CodeTextLimits::EMAIL],
            ['lstr_code_donors', 'url', CodeTextLimits::DONOR_URL],
            ['lstr_code_categories', 'name', CodeTextLimits::CATEGORY],
            ['lstr_code_sizes', 'label', CodeTextLimits::SIZE],
        ];
        foreach ($widths as [$table, $column, $limit]) {
            self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \((.*?)\) ENGINE/s', $install, $m), $table);
            self::assertSame(1, preg_match('/`' . $column . '`\s+VARCHAR\((\d+)\)/', $m[1], $w), "{$table}.{$column}");
            self::assertSame($limit, (int) $w[1], "{$table}.{$column}");
        }
    }

    // -----------------------------------------------------------------------
    // Listing codes
    // -----------------------------------------------------------------------

    public function testSizeLabels(): void
    {
        $this->refused('addSize', ['fid' => '1'], ['label' => str_repeat('s', 101)], 'A size label can be up to 100 characters');
        $this->refused('editSize', ['fid' => '1', 'sid' => '1'], ['label' => str_repeat('s', 101)], 'A size label can be up to 100 characters', '&edit_size=1');
        self::assertSame(['Old size'], $this->column('SELECT label FROM lstr_code_sizes'));

        $this->saved('addSize', ['fid' => '1'], ['label' => str_repeat('s', 100)]);
        $this->saved('editSize', ['fid' => '1', 'sid' => '1'], ['label' => str_repeat('t', 100)]);
        self::assertSame([str_repeat('t', 100), str_repeat('s', 100)], $this->column('SELECT label FROM lstr_code_sizes ORDER BY id'));
    }

    public function testCategoryNames(): void
    {
        $this->refused('addCategory', ['fid' => '1'], ['name' => str_repeat('c', 101)], 'A category name can be up to 100 characters');
        $this->refused('editCategory', ['fid' => '1', 'cid' => '1'], ['name' => str_repeat('c', 101)], 'A category name can be up to 100 characters', '&edit_cat=1');
        self::assertSame(['Old category'], $this->column('SELECT name FROM lstr_code_categories'));

        $this->saved('addCategory', ['fid' => '1'], ['name' => str_repeat('c', 100)]);
        $this->saved('editCategory', ['fid' => '1', 'cid' => '1'], ['name' => str_repeat('d', 100)]);
        self::assertSame([str_repeat('d', 100), str_repeat('c', 100)], $this->column('SELECT name FROM lstr_code_categories ORDER BY id'));
    }

    public function testDonors(): void
    {
        // An email is also checked as an address now, and PHP's check takes at most 254 characters.
        $email   = str_repeat('e', 64) . '@' . str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 61);
        $atLimit = ['name' => str_repeat('n', 150), 'email' => $email, 'url' => 'https://example.com/' . str_repeat('u', 480)];
        foreach ([['name', 151, 'A donor name can be up to 150 characters'], ['email', 256, 'A donor email can be up to 255 characters'], ['url', 501, 'A donor URL can be up to 500 characters']] as [$key, $length, $message]) {
            $tooLong       = $atLimit;
            $tooLong[$key] = str_pad($key === 'url' ? 'https://example.com/' : '', $length, 'x');
            $this->refused('addDonor', ['fid' => '1'], $tooLong, $message);
            $this->refused('editDonor', ['fid' => '1', 'did' => '1'], $tooLong, $message, '&edit_donor=1');
        }
        self::assertSame([['name' => 'Old donor', 'email' => null, 'url' => null]], $this->rows('SELECT name, email, url FROM lstr_code_donors'));

        $this->saved('addDonor', ['fid' => '1'], $atLimit);
        $this->saved('editDonor', ['fid' => '1', 'did' => '1'], $atLimit);
        self::assertSame([$atLimit, $atLimit], $this->rows('SELECT name, email, url FROM lstr_code_donors ORDER BY id'));
    }

    public function testTheLabelBox(): void
    {
        $this->refused('assignName', ['fid' => '1', 'id' => '1'], ['name' => str_repeat('l', 151)], 'A label can be up to 150 characters');
        self::assertSame(['Old label'], $this->column('SELECT name FROM lstr_codes WHERE id = 1'));

        $this->saved('assignName', ['fid' => '1', 'id' => '1'], ['name' => str_repeat('l', 150)]);
        self::assertSame([str_repeat('l', 150)], $this->column('SELECT name FROM lstr_codes WHERE id = 1'));
    }

    /** Edit Code saves in several steps; a value that's too long stops all of them. */
    public function testEditCodeSavesNothingWhenOneValueIsTooLong(): void
    {
        $fits = ['name' => 'New label', 'submitter_name' => 'Ana', 'submitter_email' => 'ana@example.com', 'submitter_url' => 'https://ana.example/', 'status' => 'pending', 'donor_id' => '1'];
        $cases = [
            ['name', str_repeat('l', 151), 'A label can be up to 150 characters'],
            ['submitter_name', str_repeat('n', 151), 'A submitter name can be up to 150 characters'],
            ['submitter_url', 'https://example.com/' . str_repeat('u', 236), 'A submitter URL can be up to 255 characters'],
        ];
        foreach ($cases as [$key, $value, $message]) {
            $this->refused('updateCode', ['fid' => '1', 'id' => '1'], [$key => $value] + $fits, $message);
        }
        self::assertSame(
            [['name' => 'Old label', 'status' => 'approved', 'donor_id' => null, 'submitter_name' => null, 'submitter_url' => null]],
            $this->rows('SELECT name, status, donor_id, submitter_name, submitter_url FROM lstr_codes WHERE id = 1'),
        );

        $atLimit = ['name' => str_repeat('l', 150), 'submitter_name' => str_repeat('n', 150), 'submitter_url' => 'https://example.com/' . str_repeat('u', 235)] + $fits;
        $this->saved('updateCode', ['fid' => '1', 'id' => '1'], $atLimit);
        self::assertSame(
            [['name' => $atLimit['name'], 'status' => 'pending', 'donor_id' => 1, 'submitter_name' => $atLimit['submitter_name'], 'submitter_url' => $atLimit['submitter_url']]],
            $this->rows('SELECT name, status, donor_id, submitter_name, submitter_url FROM lstr_codes WHERE id = 1'),
        );
    }

    /** Upload refuses before it adds a donor, whether that's a new one or a past submitter's name. */
    public function testUploadChecksTheDonorFirst(): void
    {
        $this->refused('upload', ['fid' => '1'], ['donor_id' => 's:' . str_repeat('p', 151)], 'A donor name can be up to 150 characters');
        $this->refused('upload', ['fid' => '1'], ['new_donor_name' => str_repeat('n', 151)], 'A donor name can be up to 150 characters');
        $this->refused('upload', ['fid' => '1'], ['new_donor_name' => 'Ana', 'new_donor_url' => 'https://example.com/' . str_repeat('u', 481)], 'A donor URL can be up to 500 characters');
        self::assertSame(['Old donor'], $this->column('SELECT name FROM lstr_code_donors'));

        // At the limit it goes on to the files, of which there are none.
        $response = $this->call(CodesController::class, 'upload', ['fid' => '1'], ['new_donor_name' => str_repeat('n', 150)]);
        self::assertSame(302, $response->getStatus());
        self::assertSame('No files selected for upload.', $_SESSION['lstr_flash_error'] ?? null);
    }

    // -----------------------------------------------------------------------
    // Collective codes
    // -----------------------------------------------------------------------

    public function testEditCollectiveCodeSavesNothingWhenOneValueIsTooLong(): void
    {
        $fits  = ['name' => 'New label', 'submitter_name' => 'Ana', 'submitter_url' => 'https://ana.example/', 'status' => 'approved', '_tab' => 'pending'];
        $cases = [
            ['name', str_repeat('l', 151), 'A label can be up to 150 characters'],
            ['submitter_name', str_repeat('n', 151), 'A submitter name can be up to 150 characters'],
            ['submitter_url', 'https://example.com/' . str_repeat('u', 236), 'A submitter URL can be up to 255 characters'],
        ];
        foreach ($cases as [$key, $value, $message]) {
            $response = $this->call(GlobalCodesController::class, 'updateCollective', ['id' => '2'], [$key => $value] + $fits);
            self::assertSame('https://luster.test/admin/codes?collective=1&tab=pending', $response->getRedirectUrl(), $key);
            self::assertStringStartsWith($message, (string) ($_SESSION['lstr_flash_error'] ?? ''), $key);
            self::assertSame([], $this->writes(), $key);
        }
        self::assertSame([['name' => 'Old collective', 'status' => 'pending']], $this->rows('SELECT name, status FROM lstr_codes WHERE id = 2'));

        $response = $this->call(GlobalCodesController::class, 'updateCollective', ['id' => '2'], ['name' => str_repeat('l', 150), 'status' => 'pending'] + $fits);
        self::assertSame('Code updated.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame([['name' => str_repeat('l', 150), 'status' => 'pending']], $this->rows('SELECT name, status FROM lstr_codes WHERE id = 2'));
    }

    public function testCollectiveUploadChecksTheDonorFirst(): void
    {
        foreach ([['donor_id' => 's:' . str_repeat('p', 151)], ['new_donor_name' => str_repeat('n', 151)]] as $post) {
            $this->call(GlobalCodesController::class, 'uploadCollective', [], $post);
            self::assertSame('A donor name can be up to 150 characters, so nothing was saved.', $_SESSION['lstr_flash_error'] ?? null);
        }
        // A collective code keeps its donor's website on the code, which holds 255.
        $this->call(GlobalCodesController::class, 'uploadCollective', [], ['new_donor_name' => 'Ana', 'new_donor_url' => 'https://example.com/' . str_repeat('u', 236)]);
        self::assertSame('A donor URL can be up to 255 characters, so nothing was saved.', $_SESSION['lstr_flash_error'] ?? null);

        $this->call(GlobalCodesController::class, 'uploadCollective', [], ['new_donor_name' => str_repeat('n', 150), 'new_donor_url' => 'https://example.com/' . str_repeat('u', 235)]);
        self::assertSame('No files selected for upload.', $_SESSION['lstr_flash_error'] ?? null);
    }

    // -----------------------------------------------------------------------

    /**
     * @param array<string, string> $params
     * @param array<string, string> $post
     */
    private function call(string $controller, string $method, array $params, array $post): Response
    {
        unset($_SESSION['lstr_flash_error'], $_SESSION['lstr_flash_success']);
        $this->pdo->statements = [];

        return (new $controller($this->app))->$method(new Request([], $post, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []), $params);
    }

    /**
     * Refused with the message, sent back to the form it came from, and nothing written.
     *
     * @param array<string, string> $params
     * @param array<string, string> $post
     */
    private function refused(string $method, array $params, array $post, string $message, string $editSuffix = ''): void
    {
        $response = $this->call(CodesController::class, $method, $params, $post);
        self::assertSame(302, $response->getStatus(), $method);
        self::assertSame('https://luster.test/admin/listings/1/edit?tab=codes' . $editSuffix, $response->getRedirectUrl(), $method);
        self::assertSame($message . ', so nothing was saved.', $_SESSION['lstr_flash_error'] ?? null, $method);
        self::assertSame([], $this->writes(), $method);
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $post
     */
    private function saved(string $method, array $params, array $post): void
    {
        $this->call(CodesController::class, $method, $params, $post);
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, $method);
        self::assertNotSame([], $this->writes(), $method);
    }

    /** @return list<string> */
    private function writes(): array
    {
        return $this->pdo->statementsMatching('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i');
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return $this->pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        return array_map(
            static fn(array $row): array => array_map(static fn($v) => is_numeric($v) && (string) (int) $v === (string) $v ? (int) $v : $v, $row),
            $this->pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC),
        );
    }
}
