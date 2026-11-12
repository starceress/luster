<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Models\Listing;
use Luster\Repositories\ListingRepo;
use Luster\Support\ListingRowRenderer;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PHPUnit\Framework\TestCase;

/**
 * The public Owned list's order (ListingRepo::getFiltered()'s $sortBy and
 * $order, set by $luster_sort_by and $luster_order on the host page):
 *
 *  - Title, subject or opened date, each A to Z (oldest first) or Z to A
 *    (newest first). The default is still title, A to Z.
 *  - Listings with the same subject or date stay A to Z by title either way.
 *  - A blank subject or date goes last either way.
 *  - Each option falls back on its own: an unknown sort keeps the direction,
 *    an unknown direction keeps the sort.
 *
 * Both table layouts: `owned` (title) and `enth_fanlistings` (name).
 */
final class ListingRepoSortTest extends TestCase
{
    private const SHARED_DDL = <<<SQL
CREATE TABLE lstr_listing_lifecycle (
    fanlisting_id    INTEGER NOT NULL PRIMARY KEY,
    lifecycle_status TEXT    NOT NULL,
    archived_at      TEXT    NULL,
    legacy_upcoming  INTEGER NOT NULL DEFAULT 0,
    legacy_trouble   INTEGER NOT NULL DEFAULT 0,
    adopted_to_name  TEXT    NULL,
    adopted_to_url   TEXT    NULL,
    archive_note     TEXT    NULL
);
CREATE TABLE lstr_categories (
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    name      TEXT NOT NULL,
    slug      TEXT NOT NULL DEFAULT '',
    source    TEXT NOT NULL DEFAULT '',
    parent_id INTEGER NULL
);
CREATE TABLE lstr_listing_categories (
    fanlisting_id INTEGER NOT NULL,
    category_id   INTEGER NOT NULL
)
SQL;

    private const OWNED_DDL = <<<SQL
CREATE TABLE owned (
    listingid   INTEGER PRIMARY KEY AUTOINCREMENT,
    title       TEXT    NOT NULL DEFAULT '',
    url         TEXT    NOT NULL DEFAULT 'https://example.com',
    email       TEXT    NOT NULL DEFAULT '',
    subject     TEXT    NULL,
    status      INTEGER NOT NULL DEFAULT 2,
    dbtable     TEXT    NOT NULL DEFAULT '',
    additional  TEXT    NOT NULL DEFAULT '',
    catid       TEXT    NOT NULL DEFAULT '',
    category_id INTEGER NULL,
    opened      TEXT    NULL
);
SQL;

    private const ENTH_DDL = <<<SQL
CREATE TABLE enth_fanlistings (
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    name     TEXT    NOT NULL DEFAULT '',
    subject  TEXT    NULL,
    url      TEXT    NOT NULL DEFAULT 'https://example.com',
    upcoming INTEGER NOT NULL DEFAULT 0,
    trouble  INTEGER NOT NULL DEFAULT 0,
    opened   TEXT    NULL
);
SQL;

    private Database $db;
    private ListingRepo $repo;
    private bool $owned;

    /** @return array<string, array{0: bool}> */
    public static function layoutProvider(): array
    {
        return ['owned' => [true], 'enth_' => [false]];
    }

    private function layout(bool $owned): void
    {
        $this->owned = $owned;
        $this->db    = SqliteDatabase::make(($owned ? self::OWNED_DDL : self::ENTH_DDL) . self::SHARED_DDL);
        $this->repo  = new ListingRepo($this->db, $this->makeConfig($owned ? [] : ['enth_table_prefix' => 'enth_']));
    }

    /** @param array<string,mixed> $values */
    private function makeConfig(array $values): Config
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_test_cfg_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export($values, true) . ';');
        $config = new Config($path);
        unlink($path);
        return $config;
    }

    /** A listing: 'current', 'upcoming' or 'pending'. */
    private function add(string $title, ?string $subject = null, ?string $opened = null, string $status = 'current'): int
    {
        $pdo = $this->db->pdo();
        if ($this->owned) {
            $pdo->prepare('INSERT INTO owned (title, subject, opened, status) VALUES (:t, :s, :o, :st)')->execute([
                't' => $title, 's' => $subject, 'o' => $opened, 'st' => ['current' => 2, 'upcoming' => 1, 'pending' => 0][$status],
            ]);
        } else {
            $pdo->prepare('INSERT INTO enth_fanlistings (name, subject, opened, upcoming, trouble) VALUES (:t, :s, :o, :u, :tr)')->execute([
                't' => $title, 's' => $subject, 'o' => $opened, 'u' => (int) ($status === 'upcoming'), 'tr' => (int) ($status === 'pending'),
            ]);
        }
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param Listing[] $listings
     * @return list<string>
     */
    private static function titles(array $listings): array
    {
        return array_map(static fn(Listing $l): string => $l->title, $listings);
    }

    /** @return list<string> */
    private function sorted(string $sortBy, string $order, string $status = 'current', ?int $categoryId = null): array
    {
        return self::titles($this->repo->getFiltered($status, $categoryId, false, $sortBy, $order));
    }

    /** Four listings, in no order: two subjects that start alike, and a series listing. */
    private function addFour(): void
    {
        $this->add('Moon', 'Zelda: Din', '2020-05-01');
        $this->add('Sun', 'Akatsuki No Yona: Yona', '2022-01-01');
        $this->add('Star', 'Akatsuki No Yona: Hak', '2019-03-01');
        $this->add('Comet', 'Akatsuki No Yona', '2021-07-01');
    }

    /** @dataProvider layoutProvider */
    public function testTheDefaultIsStillTitleAToZ(bool $owned): void
    {
        $this->layout($owned);
        $this->addFour();

        self::assertSame(['Comet', 'Moon', 'Star', 'Sun'], self::titles($this->repo->getFiltered('current')));
    }

    /** @dataProvider layoutProvider */
    public function testEachSortWorksBothWays(bool $owned): void
    {
        $this->layout($owned);
        $this->addFour();

        self::assertSame(['Comet', 'Moon', 'Star', 'Sun'], $this->sorted('title', 'asc'));
        self::assertSame(['Sun', 'Star', 'Moon', 'Comet'], $this->sorted('title', 'desc'));
        self::assertSame(['Comet', 'Star', 'Sun', 'Moon'], $this->sorted('subject', 'asc'), 'The series first, then its characters');
        self::assertSame(['Moon', 'Sun', 'Star', 'Comet'], $this->sorted('subject', 'desc'));
        self::assertSame(['Star', 'Moon', 'Comet', 'Sun'], $this->sorted('opened', 'asc'), 'Oldest first');
        self::assertSame(['Sun', 'Comet', 'Moon', 'Star'], $this->sorted('opened', 'desc'), 'Newest first');
    }

    /** @dataProvider layoutProvider */
    public function testTheSameSubjectOrDateStaysAToZByTitleEitherWay(bool $owned): void
    {
        $this->layout($owned);
        $this->add('Beta', 'Zelda', '2020-01-01');
        $this->add('Gamma', 'Aria', '2021-01-01');
        $this->add('Alpha', 'Zelda', '2020-01-01');

        self::assertSame(['Gamma', 'Alpha', 'Beta'], $this->sorted('subject', 'asc'));
        self::assertSame(['Alpha', 'Beta', 'Gamma'], $this->sorted('subject', 'desc'));
        self::assertSame(['Alpha', 'Beta', 'Gamma'], $this->sorted('opened', 'asc'));
        self::assertSame(['Gamma', 'Alpha', 'Beta'], $this->sorted('opened', 'desc'));
    }

    /** @dataProvider layoutProvider */
    public function testBlankSubjectsGoLastEitherWay(bool $owned): void
    {
        $this->layout($owned);
        $this->add('Gamma', null);
        $this->add('Beta', 'B');
        $this->add('Alpha', '');
        $this->add('Delta', 'A');

        self::assertSame(['Delta', 'Beta', 'Alpha', 'Gamma'], $this->sorted('subject', 'asc'));
        self::assertSame(['Beta', 'Delta', 'Alpha', 'Gamma'], $this->sorted('subject', 'desc'), 'Blank and missing ones together, A to Z');
    }

    /** @dataProvider layoutProvider */
    public function testBlankDatesGoLastEitherWay(bool $owned): void
    {
        $this->layout($owned);
        $this->add('Zero', 'Z', '0000-00-00');
        $this->add('Two', 'T', '2021-01-01');
        $this->add('Nothing', 'N', null);
        $this->add('One', 'O', '2020-01-01');
        $this->add('Blank', 'B', '');

        self::assertSame(['One', 'Two', 'Blank', 'Nothing', 'Zero'], $this->sorted('opened', 'asc'));
        self::assertSame(['Two', 'One', 'Blank', 'Nothing', 'Zero'], $this->sorted('opened', 'desc'), 'Every kind of no date together, A to Z');
    }

    /** @dataProvider layoutProvider */
    public function testEachOptionFallsBackOnItsOwn(bool $owned): void
    {
        $this->layout($owned);
        $this->addFour();

        self::assertSame(['Sun', 'Star', 'Moon', 'Comet'], $this->sorted('size', 'desc'), 'An unknown sort keeps Z to A, by title');
        self::assertSame(['Comet', 'Star', 'Sun', 'Moon'], $this->sorted('subject', 'sideways'), 'An unknown direction keeps subject, A to Z');
        self::assertSame(['Comet', 'Moon', 'Star', 'Sun'], $this->sorted('', ''));
        self::assertSame(['Comet', 'Moon', 'Star', 'Sun'], $this->sorted('title; DROP TABLE owned', 'asc'));
    }

    /** @dataProvider layoutProvider */
    public function testItWorksInACategoryAndForPastAndAll(bool $owned): void
    {
        $this->layout($owned);
        $moon  = $this->add('Moon', 'Zelda: Din', '2020-05-01');
        $sun   = $this->add('Sun', 'Akatsuki No Yona: Yona', '2022-01-01');
        $star  = $this->add('Star', 'Akatsuki No Yona: Hak', '2019-03-01');
        $this->add('Comet', 'Akatsuki No Yona', '2021-07-01', 'upcoming');
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO lstr_categories (id, name, slug, source) VALUES (1, 'Characters', 'characters', 'custom')");
        foreach ([$moon, $star] as $id) {
            $pdo->exec("INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES ({$id}, 1)");
        }

        self::assertSame(['Moon', 'Star'], $this->sorted('subject', 'desc', 'current', 1));

        $pdo->exec("INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status) VALUES ({$sun}, 'closed'), ({$star}, 'adopted_out')");
        self::assertSame(['Sun', 'Star'], $this->sorted('opened', 'desc', 'past'));
        self::assertSame(['Comet', 'Star', 'Sun', 'Moon'], $this->sorted('subject', 'asc', 'all'));
    }

    public function testSectionsKeepTheOrderWithinEachSection(): void
    {
        $this->layout(true);
        $this->add('Moon', 'Zelda: Din');
        $this->add('Sun', 'Akatsuki No Yona: Yona', null, 'upcoming');
        $this->add('Star', 'Akatsuki No Yona: Hak');
        $this->add('Comet', 'Akatsuki No Yona', null, 'upcoming');

        $html = ListingRowRenderer::renderTemplate(
            'Current:{each_current}[{listing_title}]{/each_current} Upcoming:{each_upcoming}[{listing_title}]{/each_upcoming}',
            $this->repo->getFiltered('all', null, false, 'subject', 'desc'),
            'https://example.com/uploads/listings',
            [],
            [],
        );

        self::assertSame('Current:[Moon][Star] Upcoming:[Sun][Comet]', $html);
    }

    // ------------------------------------------------------------------
    // Where the options come from
    // ------------------------------------------------------------------

    public function testTheOwnedEmbedOnlyTakesTheOptionsFromTheHostPage(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/public/embed/owned.php');

        self::assertStringContainsString("in_array(\$luster_sort_by ?? '', ['subject', 'opened'], true) ? (string) \$luster_sort_by : 'title'", $src);
        self::assertStringContainsString("(\$luster_order ?? '') === 'desc' ? 'desc' : 'asc'", $src);
        self::assertMatchesRegularExpression('/getFiltered\([^;]*\$_lusterSortBy,\s*\$_lusterOrder,?\s*\)/s', $src);
        self::assertDoesNotMatchRegularExpression('/\$_(GET|POST|REQUEST|COOKIE)\[[\'"](sort|order|luster_sort_by|luster_order)/', $src);
    }

    public function testEveryOwnedPreviewPanelGetsTheChosenOrder(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/Admin/EmbedCodesController.php');

        self::assertMatchesRegularExpression(
            '/\$runOwned = static function \(array \$vars\) use \(\$embedFile, \$sortBy, \$order\): string \{\s*'
            . '\$luster_return\s*= true;\s*\$luster_sort_by\s*= \$sortBy;\s*\$luster_order\s*= \$order;\s*extract\(\$vars\);/',
            $src,
            'Set before extract(), in the one function all three panels use',
        );
        self::assertSame(3, substr_count($src, "\$runOwned(["));
    }
}
