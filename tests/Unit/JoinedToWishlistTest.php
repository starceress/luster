<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Wishlist\Controllers\WishlistAdminController;
use Luster\Addons\Wishlist\JoinedCopyResult;
use Luster\Addons\Wishlist\JoinedToWishlist;
use Luster\Controllers\Admin\JoinedController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Repositories\JoinedListingRepo;
use Luster\Support\JoinedCategories;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Copying joined listings to the Wishlist (docs/PLAN_joined-to-wishlist-2026-12-16.md): Add Joined
 * Listing's "Also add to my Wishlist" and the Joined list's Copy to Wishlist. Each copy is its own
 * wish with its own image file; the subject, categories, image and web address carry over; the
 * joined description (a private note) doesn't; every copy is Wanted; a subject already on the
 * Wishlist is skipped and named (Star, Dec 16).
 */
final class JoinedToWishlistTest extends TestCase
{
    /** A real 1x1 PNG, because the image's type is checked. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private string $root;
    private string $config;
    private PDO $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        // A Luster of its own, so nothing touches the real public/uploads.
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_joined_wish_' . uniqid('', true);
        mkdir($this->root . '/public/uploads/joined', 0777, true);
        $this->config = $this->root . '/app.php';
        file_put_contents($this->config, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // Shaped like install/index.php's and the Wishlist add-on's.
        $this->pdo->exec("CREATE TABLE lstr_joined (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL,
            image TEXT NULL, category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
            category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
            description TEXT NULL, comments TEXT NULL, listed_status TEXT NOT NULL DEFAULT 'unchecked',
            listed_checked_at TEXT NULL, listed_members_url TEXT NULL)");
        $this->pdo->exec("CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', image TEXT NULL, category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted',
            description TEXT NULL, added_at TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)");
        $this->pdo->exec('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)');
        $this->pdo->exec("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->exec("CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, installed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO lstr_addons (addon_key) VALUES ('Wishlist')");
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
        self::removeTree($this->root);
    }

    // ------------------------------------------------------------------
    // What a copy takes
    // ------------------------------------------------------------------

    public function testACopyTakesTheSubjectCategoriesImageAndWebAddress(): void
    {
        $this->picture('jn_moon.png');
        $id = $this->joined([
            'name' => 'Sailor Moon', 'url' => 'https://moon.test/', 'image' => 'jn_moon.png',
            'categories_json' => JoinedCategories::encode([['network' => 'TFL', 'name' => 'Anime'], ['network' => 'Custom', 'name' => 'Magical Girls']]),
            'description' => 'my private note', 'status' => 'pending', 'active' => 0,
        ]);

        $result = $this->copier()->copy([$this->get($id)]);

        self::assertSame(['Sailor Moon'], $result->copied);
        $wish = $this->wishes()[0];
        self::assertSame('Sailor Moon', $wish['subject']);
        self::assertSame('https://moon.test/', $wish['url']);
        self::assertSame('Anime, Magical Girls', $wish['category']);
        self::assertNull($wish['description'], 'the joined description is a private note and stays behind');
        self::assertSame('wanted', $wish['type']);
        self::assertSame(date('Y-m-d'), $wish['added_at']);
        self::assertSame(1, (int) $wish['active'], 'a hidden or pending joined listing still gives a wish that shows');
        self::assertMatchesRegularExpression('/^[0-9a-f]{13}[0-9a-f]{16}\.png$/', (string) $wish['image'], 'the copied image gets uniqid() then 16 random hex characters as its name');
        self::assertSame(base64_decode(self::PNG), file_get_contents($this->root . '/public/uploads/wishlist/' . $wish['image']));
        self::assertFileExists($this->root . '/public/uploads/wishlist/.htaccess', 'the folder has its guard');
    }

    public function testThePlainCategoryIsUsedWhenThereAreNoCategoryRows(): void
    {
        $id = $this->joined(['name' => 'Old One', 'category' => 'Music', 'categories_json' => null]);

        $this->copier()->copy([$this->get($id)]);

        self::assertSame('Music', $this->wishes()[0]['category']);
    }

    public function testOnlyAValidHttpAddressUpTo255CharactersIsCopied(): void
    {
        $fits = 'https://fits.test/' . str_repeat('a', 255 - 18);
        $rows = [
            'Script'    => 'javascript:alert(1)',
            'Ftp'       => 'ftp://files.test/',
            'Garbled'   => 'not an address',
            'Too Long'  => $fits . 'a',
            'Just Fits' => $fits,
        ];
        $items = [];
        foreach ($rows as $name => $url) {
            $this->picture("jn_{$name}.png");
            $items[] = $this->get($this->joined(['name' => $name, 'url' => $url, 'image' => "jn_{$name}.png", 'category' => 'Games']));
        }

        $result = $this->copier()->copy($items);

        self::assertSame(['Script', 'Ftp', 'Garbled', 'Too Long'], $result->urlLeftOut);
        $byName = array_column($this->wishes(), null, 'subject');
        foreach (['Script', 'Ftp', 'Garbled', 'Too Long'] as $name) {
            self::assertSame('', $byName[$name]['url'], $name);
            self::assertSame('Games', $byName[$name]['category'], "{$name}: the rest still copies");
            self::assertNotNull($byName[$name]['image'], "{$name}: the image too");
        }
        self::assertSame($fits, $byName['Just Fits']['url']);
    }

    public function testLimitsAreInCharacters(): void
    {
        $fits     = str_repeat('é', 255);
        $twoNames = [['network' => 'Custom', 'name' => str_repeat('ü', 300)], ['network' => 'Custom', 'name' => str_repeat('ö', 198)]];
        $tooMany  = [...$twoNames, ['network' => 'Custom', 'name' => 'More']];

        $result = $this->copier()->copy([
            $this->get($this->joined(['name' => $fits, 'categories_json' => JoinedCategories::encode($twoNames)])),
            $this->get($this->joined(['name' => str_repeat('è', 256), 'categories_json' => JoinedCategories::encode($tooMany)])),
            $this->get($this->joined(['name' => 'Huge Category', 'categories_json' => JoinedCategories::encode([['network' => 'Custom', 'name' => str_repeat('ß', 600)]])])),
            // Cut to 255, it's the first one's subject: one wish, never two with one subject.
            $this->get($this->joined(['name' => $fits . 'x'])),
        ]);

        [$first, $second, $third] = $this->wishes();
        self::assertSame($fits, $first['subject'], '255 characters (510 bytes) fit');
        self::assertSame(500, mb_strlen($first['category']), 'exactly 500 characters fit');
        self::assertSame(str_repeat('è', 255), $second['subject'], '256 are cut to 255');
        self::assertSame(implode(', ', array_column($twoNames, 'name')), $second['category'], 'cut at a whole name');
        self::assertSame(str_repeat('ß', 500), $third['category'], 'a single name too long on its own is cut');
        self::assertSame([str_repeat('è', 255), 'Huge Category'], $result->shortened);
        self::assertSame([$fits], $result->duplicates);
        self::assertCount(3, $this->wishes());
    }

    public function testTheWishlistEditorSavesACopiedAccentedWishAgain(): void
    {
        $subject  = str_repeat('é', 255);
        $category = [str_repeat('ü', 300), str_repeat('ö', 198)];
        $this->copier()->copy([$this->get($this->joined(['name' => $subject,
            'categories_json' => JoinedCategories::encode(array_map(static fn (string $n): array => ['network' => 'Custom', 'name' => $n], $category))]))]);
        $wishId = (int) $this->wishes()[0]['id'];

        $saved = $this->editWish($wishId, $subject, $category, str_repeat('ä', 2000));
        self::assertSame('https://luster.test/admin/wishlist', $saved->getRedirectUrl(), 'saved, in characters');

        // The editor's own checks, in characters (its refusal page needs the real templates).
        $validate = new \ReflectionMethod(WishlistAdminController::class, 'validate');
        $check    = fn (array $data): array => $validate->invoke(new WishlistAdminController($this->app()), $data + [
            'subject' => $subject, 'url' => '', 'category' => implode(', ', $category), 'type' => 'wanted',
            'description' => '', 'added_at' => '',
        ]);
        self::assertSame([], $check([]));
        self::assertSame(['Subject must be 255 characters or fewer.'], $check(['subject' => $subject . 'é']));
        self::assertSame(['Category selection is too long.'], $check(['category' => str_repeat('ü', 501)]));
        self::assertSame(['Description must be 2000 characters or fewer.'], $check(['description' => str_repeat('ä', 2001)]));
    }

    // ------------------------------------------------------------------
    // The image
    // ------------------------------------------------------------------

    public function testEachRecordOwnsItsImageFile(): void
    {
        $this->picture('jn_shared.png');
        $one = $this->joined(['name' => 'One', 'image' => 'jn_shared.png']);
        $two = $this->joined(['name' => 'Two', 'image' => 'jn_shared.png']);

        $this->copier()->copy([$this->get($one), $this->get($two)]);

        $images = array_column($this->wishes(), 'image');
        self::assertCount(2, array_unique($images), 'two joined listings sharing a file give two separate copies');
        $joinedFile = $this->root . '/public/uploads/joined/jn_shared.png';
        $wishFiles  = array_map(fn (string $f): string => $this->root . '/public/uploads/wishlist/' . $f, $images);

        unlink($joinedFile);
        foreach ($wishFiles as $file) {
            self::assertFileExists($file, 'deleting the joined image leaves the wishes\' images');
        }
        $this->picture('jn_shared.png');
        unlink($wishFiles[0]);
        self::assertFileExists($joinedFile, 'deleting a wish\'s image leaves the joined image');
        self::assertFileExists($wishFiles[1]);
    }

    public function testAnImageThatCantBeCopiedLeavesAWishWithoutOne(): void
    {
        file_put_contents($this->root . '/public/uploads/joined/notes.png', 'just text');
        $this->picture('.hidden.png');
        file_put_contents($this->root . '/public/uploads/joined/huge.png', base64_decode(self::PNG) . str_repeat("\0", 2 * 1024 * 1024));
        file_put_contents($this->root . '/public/uploads/secret.png', base64_decode(self::PNG)); // where '../' from joined/ leads
        $cases = ['Missing' => 'gone.png', 'Path' => '../secret.png', 'Dot' => '.hidden.png', 'Huge' => 'huge.png', 'Text' => 'notes.png'];
        $items = [];
        foreach ($cases as $name => $image) {
            $items[] = $this->get($this->joined(['name' => $name, 'image' => $image]));
        }

        $result = $this->copier()->copy($items);

        self::assertSame(array_keys($cases), $result->copied, 'the wishes are made');
        self::assertSame(array_keys($cases), $result->withoutImage);
        self::assertSame([null], array_values(array_unique(array_column($this->wishes(), 'image'))));
        self::assertSame([], $this->wishlistFiles());
    }

    // ------------------------------------------------------------------
    // What isn't copied
    // ------------------------------------------------------------------

    public function testAJoinedListingWithNoSubjectIsSkippedBeforeAnyImageIsCopied(): void
    {
        $this->picture('jn_a.png');
        $result = $this->copier()->copy([
            $this->get($this->joined(['name' => '', 'image' => 'jn_a.png'])),
            $this->get($this->joined(['name' => '   ', 'image' => 'jn_a.png'])),
            $this->get($this->joined(['name' => 'Real'])),
        ]);

        self::assertSame(2, $result->noSubject);
        self::assertSame(['Real'], $result->copied, 'the next one still copies');
        self::assertSame([], $this->wishlistFiles());
    }

    public function testASubjectAlreadyOnTheWishlistIsSkippedAndNamed(): void
    {
        foreach (['Rock &amp; Roll', 'éclair', 'Pokemon'] as $subject) {
            $this->pdo->prepare('INSERT INTO lstr_wishlist (subject) VALUES (?)')->execute([$subject]);
        }
        $this->picture('jn_r.png');
        $names = [' ROCK & ROLL ', 'ÉCLAIR', 'Pokémon', 'Twice', 'twice '];
        $items = array_map(fn (string $n): object => $this->get($this->joined(['name' => $n, 'image' => 'jn_r.png'])), $names);

        $result = $this->copier()->copy($items);

        self::assertSame(['ROCK & ROLL', 'ÉCLAIR', 'twice'], $result->duplicates, 'entities, spaces at the ends and Unicode capitals don\'t count');
        self::assertSame(['Pokémon', 'Twice'], $result->copied, 'accents still count; two of one subject in a batch give one wish');
        self::assertCount(2, $this->wishlistFiles(), 'a skipped one copies no image');

        $again = $this->copier()->copy($items);
        self::assertSame([], $again->copied, 'running it twice changes nothing');
        self::assertCount(5, $again->duplicates);
        self::assertCount(5, $this->wishes());
        self::assertStringContainsString('5 were already on the Wishlist: ROCK & ROLL, ÉCLAIR, Pokémon, Twice, twice.', $again->message());
    }

    public function testAWishTheDatabaseRefusesRemovesItsImageAndTheRestCarryOn(): void
    {
        $this->pdo->exec("CREATE TRIGGER no_bad BEFORE INSERT ON lstr_wishlist WHEN NEW.subject = 'Bad' BEGIN SELECT RAISE(ABORT, 'no'); END");
        $this->picture('jn_b.png');
        $log = $this->root . '/errors.log';
        $old = ini_set('error_log', $log);
        try {
            $result = $this->copier()->copy([
                $this->get($this->joined(['name' => 'Bad', 'image' => 'jn_b.png'])),
                $this->get($this->joined(['name' => 'Good', 'image' => 'jn_b.png'])),
            ]);
        } finally {
            ini_set('error_log', (string) $old);
        }

        self::assertSame(['Bad'], $result->failed);
        self::assertSame(['Good'], $result->copied);
        self::assertSame([$this->wishes()[0]['image']], $this->wishlistFiles(), 'only the saved wish keeps a file');
        self::assertStringContainsString('"Bad" wasn\'t saved', (string) file_get_contents($log));
    }

    // ------------------------------------------------------------------
    // The Wishlist Watcher
    // ------------------------------------------------------------------

    public function testTheWatcherMatchesEachNewWishAndAFailureKeepsTheCopies(): void
    {
        $asked = [];
        $found = $this->copier(static function (int $id) use (&$asked): int {
            $asked[] = $id;
            return 2;
        })->copy([$this->get($this->joined(['name' => 'A'])), $this->get($this->joined(['name' => 'B']))]);
        self::assertSame(array_map('intval', array_column($this->wishes(), 'id')), $asked);
        self::assertSame(4, $found->watcherFound);
        self::assertStringContainsString('The watcher found 4 recent updates about these subjects.', $found->message());

        $log = $this->root . '/errors.log';
        $old = ini_set('error_log', $log);
        try {
            $broken = $this->copier(static fn (int $id): int => throw new \RuntimeException('down'))
                ->copy([$this->get($this->joined(['name' => 'C']))]);
        } finally {
            ini_set('error_log', (string) $old);
        }
        self::assertSame(['C'], $broken->copied);
        self::assertTrue($broken->watcherFailed);
        self::assertCount(3, $this->wishes());
    }

    public function testAWatcherThatFailsPartWayIsStillReported(): void
    {
        $calls  = 0;
        $result = $this->copier(static function (int $id) use (&$calls): int {
            if (++$calls === 2) {
                throw new \RuntimeException('down');
            }
            return 1;
        })->copy([$this->get($this->joined(['name' => 'A'])), $this->get($this->joined(['name' => 'B'])), $this->get($this->joined(['name' => 'C']))]);

        self::assertSame(['A', 'B', 'C'], $result->copied);
        self::assertStringContainsString("The watcher found 1 recent update about these subjects. The Wishlist Watcher couldn't check the rest just now.", $result->message());
    }

    public function testAWishTheDatabaseRefusesIsntAlsoReportedAsCopiedWithoutItsAddress(): void
    {
        $this->pdo->exec("CREATE TRIGGER no_bad BEFORE INSERT ON lstr_wishlist WHEN NEW.subject = 'Bad' BEGIN SELECT RAISE(ABORT, 'no'); END");
        $old = ini_set('error_log', $this->root . '/errors.log');
        try {
            $result = $this->copier()->copy([$this->get($this->joined(['name' => 'Bad', 'url' => 'javascript:alert(1)']))]);
        } finally {
            ini_set('error_log', (string) $old);
        }

        self::assertSame(['Bad'], $result->failed);
        self::assertSame([], $result->urlLeftOut);
        self::assertStringNotContainsString('without a web address', $result->message());
    }

    // ------------------------------------------------------------------
    // The message
    // ------------------------------------------------------------------

    public function testTheMessageNamesUpToFiveSubjects(): void
    {
        $result             = new JoinedCopyResult();
        $result->copied     = ['A'];
        $result->duplicates = ['B', 'C', 'D', 'E', 'F', 'G', 'H'];
        $result->noSubject  = 1;

        self::assertSame('Copied 1 to the Wishlist. 7 were already on the Wishlist: B, C, D, E, F and 2 more. 1 had no subject, so it wasn\'t copied.', $result->message());
        self::assertTrue($result->isSuccess());
        self::assertFalse((new JoinedCopyResult())->isSuccess(), 'nothing copied and nothing already there');
    }

    // ------------------------------------------------------------------
    // The Joined pages
    // ------------------------------------------------------------------

    public function testTheBulkActionCopiesTheChosenRows(): void
    {
        $a = $this->joined(['name' => 'Alpha']);
        $this->joined(['name' => 'Beta']);
        $c = $this->joined(['name' => 'Gamma']);

        $this->joinedController()->bulkAction($this->post(['bulk_action' => 'copy_wishlist', 'ids' => [(string) $a, (string) $c]]), []);

        self::assertSame(['Alpha', 'Gamma'], array_column($this->wishes(), 'subject'));
        self::assertSame('Copied 2 to the Wishlist.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame('Copied 2 joined listings to the Wishlist: Alpha, Gamma', $this->pdo->query("SELECT description FROM lstr_activity_log WHERE action = 'wishlist.copy_from_joined'")->fetchColumn());
    }

    public function testABigCopyKeepsItsLogLineShortAndAFailedLogDoesntHideTheCopies(): void
    {
        $ids = [];
        for ($i = 1; $i <= 300; $i++) {
            $ids[] = (string) $this->joined(['name' => sprintf('%03d ', $i) . str_repeat('x', 251)]);
        }

        $this->joinedController()->bulkAction($this->post(['bulk_action' => 'copy_wishlist', 'ids' => $ids]), []);

        self::assertCount(300, $this->wishes());
        self::assertSame('Copied 300 to the Wishlist.', $_SESSION['lstr_flash_success'] ?? null);
        $line = (string) $this->pdo->query("SELECT description FROM lstr_activity_log WHERE action = 'wishlist.copy_from_joined'")->fetchColumn();
        self::assertStringEndsWith(' and 290 more', $line);
        self::assertLessThan(1200, strlen($line), "ten names of at most 100 characters, far under the column's 65,535 bytes");

        // With no log to write to, the copies and the message stay.
        $this->pdo->exec('DROP TABLE lstr_activity_log');
        $old = ini_set('error_log', $this->root . '/errors.log');
        try {
            $this->joinedController()->bulkAction($this->post(['bulk_action' => 'copy_wishlist', 'ids' => [(string) $this->joined(['name' => 'After'])]]), []);
        } finally {
            ini_set('error_log', (string) $old);
        }
        self::assertSame('Copied 1 to the Wishlist.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertCount(301, $this->wishes());
        self::assertStringContainsString("the activity log line wasn't written", (string) file_get_contents($this->root . '/errors.log'));
    }

    public function testSelectAllCopiesExactlyTheFilteredRows(): void
    {
        foreach (['Moon One', 'Moon Two', 'Sun', 'Moon Three'] as $name) {
            $this->joined(['name' => $name]);
        }

        $this->joinedController()->bulkAction($this->post(['bulk_action' => 'copy_wishlist', 'select_all' => '1', 'sa_filter_search' => 'Moon']), []);

        $copied = array_column($this->wishes(), 'subject');
        sort($copied);
        self::assertSame(['Moon One', 'Moon Three', 'Moon Two'], $copied);
    }

    public function testABadTokenCopiesNothing(): void
    {
        $id = $this->joined(['name' => 'Alpha']);

        $this->joinedController()->bulkAction(new Request([], ['_csrf' => 'forged', 'bulk_action' => 'copy_wishlist', 'ids' => [(string) $id]],
            ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']), []);

        self::assertSame([], $this->wishes());
    }

    public function testWithTheAddOnTurnedOffNothingIsCopiedButTheJoinedListingStillSaves(): void
    {
        $this->picture('jn_off.png');
        $id = $this->joined(['name' => 'Alpha', 'image' => 'jn_off.png']);
        $this->pdo->exec("INSERT INTO lstr_wishlist (subject) VALUES ('Kept from before')");
        // The pages were opened with the add-on on; then it's turned off (its tables and wishes stay).
        $this->pdo->exec("DELETE FROM lstr_addons WHERE addon_key = 'Wishlist'");

        $this->joinedController()->bulkAction($this->post(['bulk_action' => 'copy_wishlist', 'ids' => [(string) $id]]), []);
        self::assertSame("The Wishlist add-on isn't installed, so nothing was copied.", $_SESSION['lstr_flash_error'] ?? null);

        $this->joinedController()->add($this->post(['name' => 'Beta', 'url' => 'https://beta.test/', 'copy_to_wishlist' => '1']), []);
        self::assertSame("Joined listing added. It wasn't copied to the Wishlist because the Wishlist add-on isn't installed.", $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame(['Alpha', 'Beta'], $this->pdo->query('SELECT name FROM lstr_joined ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

        self::assertSame(['Kept from before'], array_column($this->wishes(), 'subject'));
        self::assertDirectoryDoesNotExist($this->root . '/public/uploads/wishlist');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM lstr_activity_log WHERE action = 'wishlist.copy_from_joined'")->fetchColumn());
    }

    public function testTheAddFormsBoxMakesBothRecordsOnlyWhenTicked(): void
    {
        $form = ['name' => 'Alpha', 'url' => 'https://alpha.test/', 'description' => 'note'];

        $this->joinedController()->add($this->post($form + ['copy_to_wishlist' => '1']), []);
        self::assertSame('Joined listing added. Copied 1 to the Wishlist.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame(['Alpha'], array_column($this->wishes(), 'subject'));

        $this->joinedController()->add($this->post(['name' => 'Beta', 'url' => 'https://beta.test/']), []);
        self::assertSame('Joined listing added.', $_SESSION['lstr_flash_success'] ?? null, 'unticked: the joined listing only');

        self::assertSame(['Alpha', 'Beta'], $this->pdo->query('SELECT name FROM lstr_joined ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(['Alpha'], array_column($this->wishes(), 'subject'));
    }

    /**
     * An invalid form comes back with neither record made. Its page is the real admin page, so
     * this runs in a process of its own with Luster's own folder as the base (the layout needs
     * the global LUSTER_BASE); no image is involved, so nothing is written under public/uploads.
     *
     * @runInSeparateProcess
     */
    public function testAnInvalidAddFormMakesNeitherRecord(): void
    {
        mkdir($this->root . '/public/assets/js', 0777, true);
        foreach (['theme-init.js', 'filter-panel-init.js', 'admin.js'] as $script) {
            touch($this->root . '/public/assets/js/' . $script);
        }
        define('LUSTER_BASE', $this->root);
        $app = new Application(dirname(__DIR__, 2), $this->config);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $this->pdo);

        $page = (new JoinedController($app))->add(new Request([], ['_csrf' => $app->getCSRF()->token(), 'name' => 'Gamma', 'url' => '', 'copy_to_wishlist' => '1'],
            ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']), []);

        self::assertNull($page->getRedirectUrl(), 'the form comes back');
        self::assertStringContainsString('name="copy_to_wishlist" value="1" checked', $page->getBody(), 'still ticked');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_joined')->fetchColumn());
        self::assertSame([], $this->wishes());
    }

    public function testAFailedCopyFromTheAddFormPointsToTheBulkActionWhichFinishesIt(): void
    {
        $this->pdo->exec("CREATE TRIGGER no_wishes BEFORE INSERT ON lstr_wishlist BEGIN SELECT RAISE(ABORT, 'no'); END");
        $old = ini_set('error_log', $this->root . '/errors.log');
        try {
            $this->joinedController()->add($this->post(['name' => 'Alpha', 'url' => 'https://alpha.test/', 'copy_to_wishlist' => '1']), []);
        } finally {
            ini_set('error_log', (string) $old);
        }
        self::assertStringEndsWith('Select it here and choose Copy to Wishlist to try again.', (string) ($_SESSION['lstr_flash_success'] ?? ''));

        $this->pdo->exec('DROP TRIGGER no_wishes');
        $id = (int) $this->pdo->query('SELECT id FROM lstr_joined')->fetchColumn();
        $this->joinedController()->bulkAction($this->post(['bulk_action' => 'copy_wishlist', 'ids' => [(string) $id]]), []);

        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_joined')->fetchColumn());
        self::assertSame(['Alpha'], array_column($this->wishes(), 'subject'));
    }

    public function testTheAddFormOffersTheBoxOnlyWithTheAddOnInstalled(): void
    {
        $vars = ['joined' => null, 'error' => '', 'old' => [], 'tfl_cats' => [], 'tafl_cats' => [], 'custom_networks' => [], 'custom_cats' => [],
            'csrf_token' => 't', 'base_url' => 'https://luster.test'];
        $view = new \Luster\Core\View(dirname(__DIR__, 2) . '/templates');

        self::assertStringContainsString('name="copy_to_wishlist"', $view->render('admin/joined/add.php', $vars + ['wishlist_on' => true]));
        self::assertStringNotContainsString('copy_to_wishlist', $view->render('admin/joined/add.php', $vars + ['wishlist_on' => false]));
        self::assertStringNotContainsString('copy_to_wishlist', $view->render('admin/joined/add.php', $vars), 'left out means off');
    }

    // ------------------------------------------------------------------

    /** A new request's Application: it reads which add-ons are installed afresh. */
    private function app(): Application
    {
        $app = new Application($this->root, $this->config);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $this->pdo);

        return $app;
    }

    private function copier(?\Closure $match = null): JoinedToWishlist
    {
        return new JoinedToWishlist($this->app()->getDatabase(), $this->root, $match);
    }

    private function joinedController(): JoinedController
    {
        return new JoinedController($this->app());
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request([], ['_csrf' => $this->app()->getCSRF()->token()] + $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    /** @param list<string> $categories */
    private function editWish(int $id, string $subject, array $categories, string $description): \Luster\Core\Response
    {
        $request = new Request([], [
            '_csrf' => $this->app()->getCSRF()->token(), 'subject' => $subject, 'url' => '', 'type' => 'wanted',
            'cat_network' => array_fill(0, count($categories), 'Custom'), 'cat_name' => $categories,
            'description' => $description, 'added_at' => date('Y-m-d'), 'sort_order' => '0', 'active' => '1',
        ], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);

        return (new WishlistAdminController($this->app()))->edit($request, ['id' => (string) $id]);
    }

    /** @param array<string, mixed> $row */
    private function joined(array $row): int
    {
        $row += ['name' => 'Listing', 'url' => 'https://listing.test/', 'category' => '', 'categories_json' => null];
        $columns = array_keys($row);
        $this->pdo->prepare('INSERT INTO lstr_joined (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
            ->execute(array_values($row));

        return (int) $this->pdo->lastInsertId();
    }

    private function get(int $id): \Luster\Models\JoinedListing
    {
        $joined = (new JoinedListingRepo($this->app()->getDatabase()))->getById($id);
        self::assertNotNull($joined);

        return $joined;
    }

    private function picture(string $name): void
    {
        file_put_contents($this->root . '/public/uploads/joined/' . $name, base64_decode(self::PNG));
    }

    /** @return list<array<string, mixed>> */
    private function wishes(): array
    {
        return $this->pdo->query('SELECT * FROM lstr_wishlist ORDER BY id')->fetchAll();
    }

    /** @return list<string> The pictures in the Wishlist's folder (not its .htaccess). */
    private function wishlistFiles(): array
    {
        return array_values(array_map('basename', glob($this->root . '/public/uploads/wishlist/*') ?: []));
    }

    private static function removeTree(string $path): void
    {
        foreach (glob($path . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $item) {
            is_dir($item) ? self::removeTree($item) : unlink($item);
        }
        rmdir($path);
    }
}
