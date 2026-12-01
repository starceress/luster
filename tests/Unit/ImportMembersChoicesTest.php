<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportMembersController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Import Members' guards around a Listing Admin central members table, through the real
 * controller on SQLite. The session is set up as the upload step leaves it (the dump
 * loader itself needs MySQL, so the file's table is made here), then the real choose()
 * and run() take over.
 *
 * - With members for two listings and none picked, Import brings in nothing.
 * - The Import form says which upload, table and listing its page showed: one pressed
 *   after another tab picked a different listing brings in nothing.
 * - When the count of listings can't be read, Import brings in nothing (it used to read
 *   as "no choice needed" and bring in every listing's members).
 */
final class ImportMembersChoicesTest extends TestCase
{
    private const PREFIX = 'lstr_im_t1_';

    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_im_choices_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            "CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '',
                additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL)",
            "INSERT INTO owned (listingid, title, subject, dbtable) VALUES (3, 'Moon FL', 'The Moon', 'fl_moon')",
            "CREATE TABLE fl_moon (email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, password TEXT NOT NULL DEFAULT '',
                showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 0, added TEXT NULL)",
            "CREATE TABLE lstr_pending_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, member_email TEXT NOT NULL, changes TEXT NOT NULL DEFAULT '', submitted_at TEXT NULL)",
            "CREATE TABLE lstr_fan_password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, email TEXT NOT NULL, token_hash TEXT NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NULL)",
            "CREATE TABLE lstr_collective_update_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL, email TEXT NOT NULL, expires_at TEXT NOT NULL, used_at TEXT NULL, created_at TEXT NULL)",
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->uploaded();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
    }

    /**
     * What the upload step leaves: the file's Listing Admin members table (listing 1 has
     * one member, listing 2 two) and the session pointing at it, with nothing picked.
     */
    private function uploaded(): void
    {
        $this->pdo->quiet('DROP TABLE IF EXISTS ' . self::PREFIX . 'members');
        $this->pdo->quiet('CREATE TABLE ' . self::PREFIX . "members (mID INTEGER PRIMARY KEY, fNiq INTEGER NOT NULL, mEmail TEXT NOT NULL,
            mName TEXT NOT NULL, mCountry TEXT NOT NULL DEFAULT '', mPending INTEGER NOT NULL DEFAULT 0)");
        $this->pdo->quiet('INSERT INTO ' . self::PREFIX . "members VALUES (1, 1, 'la-one@example.com', 'LA One', 'Peru', 0),
            (2, 2, 'la-two@example.com', 'LA Two', 'Peru', 0), (3, 2, 'la-three@example.com', 'LA Three', 'Peru', 0)");

        $_SESSION = [
            'lstr_admin_id'             => 1,
            'lstr_imembers_listing_id'  => 3,
            'lstr_imembers_temp_tables' => ['members'],
            'lstr_imembers_temp_prefix' => self::PREFIX,
            'lstr_imembers_tables'      => ['members' => ['format' => 'listing_admin', 'total' => 3]],
            'lstr_imembers_refused'     => 0,
            'lstr_imembers_mapping'     => ['table' => 'members'],
        ];
        // The upload's own last step: the table worked out for the preview.
        $this->choose([]);
    }

    /** @param array<string, string> $body */
    private static function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    /** @param array<string, string> $body */
    private function choose(array $body): void
    {
        (new ImportMembersController($this->app))->choose(self::post($body + ['table' => 'members']), []);
    }

    /** Import pressed on a page that showed $listing ('' for none picked). */
    private function pressImport(string $listing, string $upload = self::PREFIX): string
    {
        unset($_SESSION['lstr_flash_error']);
        $response = (new ImportMembersController($this->app))->run(self::post(['upload' => $upload, 'table' => 'members', 'la_listing' => $listing]), []);

        return (string) $response->getRedirectUrl();
    }

    /** @return list<string> */
    private function members(): array
    {
        return $this->pdo->query('SELECT email FROM fl_moon ORDER BY email')->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testWithTwoListingsAndNonePickedNothingComesIn(): void
    {
        self::assertSame([1 => 1, 2 => 2], $_SESSION['lstr_imembers_listings']);

        $to = $this->pressImport('');

        self::assertSame('https://luster.test/admin/import-members/preview', $to);
        self::assertStringContainsString('Pick which listing', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame([], $this->members());
    }

    public function testAnImportFromAPageAnotherTabChangedBringsInNothing(): void
    {
        $this->choose(['la_listing' => '2']);   // this tab shows listing 2
        $this->choose(['la_listing' => '1']);   // another tab picks listing 1

        self::assertSame('https://luster.test/admin/import-members/preview', $this->pressImport('2'), 'The listing 2 page is out of date');
        self::assertStringContainsString('out of date', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame([], $this->members(), 'Nothing came in');

        self::assertSame('https://luster.test/admin/import-members/preview', $this->pressImport('1', 'lstr_im_other_'), 'Another upload\'s page too');
        self::assertSame([], $this->members());

        self::assertSame('https://luster.test/admin/import-members/result', $this->pressImport('1'), 'The page that shows what\'s picked imports');
        self::assertSame(['la-one@example.com'], $this->members(), 'Listing 1\'s member, and only that');
    }

    public function testAFailedCountOfListingsBringsInNothing(): void
    {
        $this->pdo->failOn = '/GROUP BY `fNiq`/';
        $this->choose([]);
        $this->pdo->failOn = null;

        self::assertTrue($_SESSION['lstr_imembers_mapping']['listings_unread'] ?? false);
        self::assertSame([], $_SESSION['lstr_imembers_listings'], 'No listings to pick');

        $to = $this->pressImport('');

        self::assertSame('https://luster.test/admin/import-members/preview', $to);
        self::assertStringContainsString('couldn\'t read which Listing Admin listings', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame([], $this->members(), 'Not every listing\'s members, and not any');
    }
}
