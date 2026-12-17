<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\CodesController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Support\CodesTemplateRenderer;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Only http(s) donor websites are linked or saved (S5 of the Code Categories & Donors plan):
 * the built-in codes page, a custom codes template, and the admin's donor actions.
 */
final class CodeDonorWebsitesTest extends TestCase
{
    // ------------------------------------------------------------------
    // The public page
    // ------------------------------------------------------------------

    public function testACustomTemplateLinksOnlyAWebsite(): void
    {
        $tpl   = '{each_code}[{code_donor_name}|{code_donor_url}|{if_donor_url}LINK{/if_donor_url}{if_no_donor_url}TEXT{/if_no_donor_url}]{/each_code}';
        $cases = [
            'a bad own website falls back to the donor\'s' => [self::code(5, 'Ann', 'javascript:alert(1)'), self::donor(5, 'Bob', 'https://bob.example/'), '[Ann|https://bob.example/|LINK]'],
            'a bad donor website is no website'          => [self::code(5), self::donor(5, 'Bob', 'data:text/html,x'), '[Bob||TEXT]'],
            'both bad'                                   => [self::code(5, 'Ann', 'javascript:x'), self::donor(5, 'Bob', 'ftp://bob.example/'), '[Ann||TEXT]'],
            'a good own website wins'                    => [self::code(5, 'Ann', 'https://ann.example/'), self::donor(5, 'Bob', 'https://bob.example/'), '[Ann|https://ann.example/|LINK]'],
        ];
        foreach ($cases as $what => [$code, $donor, $expected]) {
            self::assertSame($expected, CodesTemplateRenderer::render($tpl, [$code], [], [5 => $donor], '/uploads/codes'), $what);
        }
    }

    public function testTheBuiltInPageLinksOnlyAWebsite(): void
    {
        $page = self::builtIn(
            [self::code(1, 'Ann', 'javascript:alert(1)'), self::code(2, null, null, 7), self::code(3, 'Cy', 'https://cy.example/')],
            [7 => self::donor(7, 'Dee', 'JAVASCRIPT:alert(2)')],
        );

        self::assertStringNotContainsStringIgnoringCase('javascript:', $page);
        self::assertStringContainsString('by Ann</span>', $page);
        self::assertStringContainsString('by Dee</span>', $page);
        self::assertStringContainsString('<a href="https://cy.example/" target="_blank" rel="noopener noreferrer">Cy</a>', $page);
    }

    public function testTheAdminCodesTableLinksOnlyAWebsite(): void
    {
        $codes = [self::code(1), self::code(2)];
        $draw  = static function () use ($codes): string {
            $_tblGroups  = ['88x31' => ['label' => '88x31', 'codes' => $codes]];
            $_tblUploads = '/uploads/codes';
            $_tblDonor   = static fn (object $c): array => $c->id === 1
                ? ['name' => 'Eve', 'url' => 'javascript:alert(1)']
                : ['name' => 'Fay', 'url' => 'https://fay.example/'];
            $_tblCats    = null;
            ob_start();
            include dirname(__DIR__, 2) . '/templates/admin/codes/_table.php';

            return (string) ob_get_clean();
        };
        $page = $draw();

        self::assertStringNotContainsStringIgnoringCase('javascript:', $page);
        self::assertStringContainsString('<span>Eve</span>', $page);
        self::assertStringContainsString('href="https://fay.example/"', $page);
    }

    // ------------------------------------------------------------------
    // Saving a donor in the admin
    // ------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testTheAdminRefusesABadEmailOrWebsiteAndSavesAGoodOne(): void
    {
        [$app, $pdo, $root] = self::app();
        $controller  = new CodesController($app);
        $post        = static fn (array $body): Request => new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);

        foreach ([
            [['name' => 'Eve', 'url' => 'https://%'], "The donor's website has to start with http:// or https://."],
            [['name' => 'Eve', 'email' => 'not-an-address'], "The donor's email isn't an email address."],
            [['name' => 'Eve', 'url' => 'javascript:alert(1)'], "The donor's website has to start with http:// or https://."],
            [['name' => 'Eve', 'url' => 'example.com'], "The donor's website has to start with http:// or https://."],
        ] as [$body, $message]) {
            $controller->addDonor($post($body), ['fid' => '1']);
            self::assertStringStartsWith($message, (string) ($_SESSION['lstr_flash_error'] ?? ''), json_encode($body));
            self::assertSame(['donor_id' => null, 'name' => 'Eve', 'email' => $body['email'] ?? '', 'url' => $body['url'] ?? ''],
                $_SESSION[CodesController::DONOR_TYPED] ?? null, 'what was typed is kept for the form');
            unset($_SESSION['lstr_flash_error'], $_SESSION[CodesController::DONOR_TYPED]);
        }
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM lstr_code_donors')->fetchColumn(), 'nothing was saved');

        // A name of only spaces gets past the browser's "required": refused, and the rest kept.
        $controller->addDonor($post(['name' => '   ', 'email' => 'fay@example.com', 'url' => 'https://fay.example/']), ['fid' => '1']);
        self::assertSame('Donor name is required.', $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame(['donor_id' => null, 'name' => '', 'email' => 'fay@example.com', 'url' => 'https://fay.example/'], $_SESSION[CodesController::DONOR_TYPED] ?? null);
        unset($_SESSION['lstr_flash_error'], $_SESSION[CodesController::DONOR_TYPED]);

        $controller->addDonor($post(['name' => 'Fay', 'email' => 'fay@example.com', 'url' => 'https://fay.example/']), ['fid' => '1']);
        self::assertSame([['Fay', 'fay@example.com', 'https://fay.example/']], $pdo->query('SELECT name, email, url FROM lstr_code_donors')->fetchAll(\PDO::FETCH_NUM));
        $id = (int) $pdo->query('SELECT id FROM lstr_code_donors')->fetchColumn();

        $controller->editDonor($post(['name' => 'Fay B', 'url' => 'data:text/html,x']), ['fid' => '1', 'did' => (string) $id]);
        self::assertStringStartsWith("The donor's website has to start with http:// or https://.", (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame(['donor_id' => $id, 'name' => 'Fay B', 'email' => '', 'url' => 'data:text/html,x'], $_SESSION[CodesController::DONOR_TYPED] ?? null);
        self::assertSame('https://fay.example/', $pdo->query('SELECT url FROM lstr_code_donors')->fetchColumn(), 'the edit changed nothing');

        unset($_SESSION['lstr_flash_error'], $_SESSION[CodesController::DONOR_TYPED]);
        $controller->editDonor($post(['name' => ' ', 'email' => 'new@example.com', 'url' => 'https://new.example/']), ['fid' => '1', 'did' => (string) $id]);
        self::assertSame('Donor name is required.', $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame(['donor_id' => $id, 'name' => '', 'email' => 'new@example.com', 'url' => 'https://new.example/'], $_SESSION[CodesController::DONOR_TYPED] ?? null);
        unset($_SESSION['lstr_flash_error'], $_SESSION[CodesController::DONOR_TYPED]);

        $controller->editDonor($post(['name' => 'Fay', 'email' => '', 'url' => '']), ['fid' => '1', 'did' => (string) $id]);
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION);
        self::assertSame([null, null], $pdo->query('SELECT email, url FROM lstr_code_donors')->fetch(\PDO::FETCH_NUM), 'both may be left empty');
        unlink($root . '/app.php');
        rmdir($root);
    }

    // ------------------------------------------------------------------

    private static function code(int $id, ?string $name = null, ?string $url = null, ?int $donorId = 5): object
    {
        return (object) [
            'id' => $id, 'listingId' => 1, 'name' => null, 'filename' => "c{$id}.png", 'width' => 88, 'height' => 31,
            'sizeId' => null, 'donorId' => $donorId, 'sortOrder' => $id, 'status' => 'approved',
            'submitterName' => $name, 'submitterEmail' => null, 'submitterUrl' => $url, 'createdAt' => '2026-01-01 00:00:00',
        ];
    }

    private static function donor(int $id, string $name, ?string $url): object
    {
        return (object) ['id' => $id, 'listingId' => 1, 'name' => $name, 'email' => null, 'url' => $url];
    }

    /** templates/default/codes.php with these codes and donors, as the embed draws it. */
    private static function builtIn(array $codes, array $donorMap): string
    {
        $vars = [
            'codes' => $codes, 'grouped' => ['88x31' => ['label' => '88x31', 'codes' => $codes]],
            'categories' => [], 'cat_map' => [], 'category_map' => [],
            'donors' => array_values($donorMap), 'donor_map' => $donorMap,
            'uploads_url' => '/uploads/codes', 'base_url' => 'https://luster.test', 'listing_title' => 'Moon',
        ];
        $draw = static function (array $__vars): string {
            extract($__vars);
            ob_start();
            include dirname(__DIR__, 2) . '/templates/default/codes.php';

            return (string) ob_get_clean();
        };

        return $draw($vars);
    }

    /** @return array{Application, TracingPdo, string} */
    private static function app(): array
    {
        if (!defined('LUSTER_BASE')) {
            define('LUSTER_BASE', dirname(__DIR__, 2));
        }
        $_SESSION = ['lstr_admin_id' => 1, 'lstr_admin_username' => 'admin'];
        $root     = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_donor_sites_' . uniqid('', true);
        mkdir($root, 0777, true);
        file_put_contents($root . '/app.php', '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $root . '/app.php');
        $pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $pdo);
        foreach ([
            "CREATE TABLE owned (listingid INTEGER PRIMARY KEY, dbtable TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
                subject TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
                category_id INTEGER NULL, opened TEXT NULL, status INTEGER NOT NULL DEFAULT 2, imagefile TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')",
            "INSERT INTO owned (listingid, subject, title, dbtable) VALUES (1, 'Moon', 'T', 'fl_moon')",
            'CREATE TABLE lstr_code_donors (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, name TEXT NOT NULL, email TEXT NULL, url TEXT NULL)',
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
                action TEXT NOT NULL DEFAULT '', description TEXT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
        ] as $sql) {
            $pdo->quiet($sql);
        }

        return [$app, $pdo, $root];
    }
}
