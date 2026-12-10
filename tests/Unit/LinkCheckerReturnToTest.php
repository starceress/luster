<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\LinkCheckerController;
use Luster\Core\Application;
use Luster\Core\CsrfException;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Support\AdminSessionKey;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Every Link Checker action comes back to the page it was clicked on: the same tab,
 * filters, sorting and page (return_to), not wherever the action is about. That holds
 * when the form's security token is refused too, which happens in CsrfMiddleware,
 * before the action is reached.
 */
final class LinkCheckerReturnToTest extends TestCase
{
    private const BASE = 'https://luster.test';

    private const EXPIRED = 'That form had expired, so nothing was changed. Please try again.';

    /** Every Link Checker form and the page it comes back to. */
    private const FORM_PAGES = [
        'apply-affiliate-redirect' => '/admin/link-checker',
        'apply-joined-redirect'    => '/admin/link-checker',
        'apply-tfl-url-joined'     => '/admin/link-checker',
        'apply-member-redirect'    => '/admin/link-checker',
        'reset-affiliates'         => '/admin/link-checker',
        'reset-joined'             => '/admin/link-checker',
        'reset-members'            => '/admin/link-checker',
        'scan-members'             => '/admin/link-checker',
        'reset-all'                => '/admin/link-checker/settings',
        'settings'                 => '/admin/link-checker/settings',
        'save-cron-settings'       => '/admin/link-checker/settings',
    ];

    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1, AdminSessionKey::KEY => AdminSessionKey::of('hash-at-sign-in')];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_lc_return_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => self::BASE], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);
        $this->pdo->quiet("CREATE TABLE lstr_affiliates (id INTEGER PRIMARY KEY AUTOINCREMENT, url TEXT NOT NULL DEFAULT '',
            link_status TEXT NULL, link_redirect_url TEXT NULL, link_checked_at TEXT NULL)");
        $this->pdo->quiet("CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
            description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)");
        // AuthMiddleware checks the signed-in account still exists, with the password it signed in with.
        $this->pdo->quiet("CREATE TABLE lstr_admin_users (id INTEGER PRIMARY KEY, password TEXT NOT NULL DEFAULT '')");
        $this->pdo->quietWith('INSERT INTO lstr_admin_users (id, password) VALUES (?, ?)', [1, 'hash-at-sign-in']);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, bool $validToken = true): Request
    {
        $token = $this->app->getCSRF()->token();
        return new Request([], ['_csrf' => $validToken ? $token : 'wrong'] + $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    /**
     * A POST to one of the admin panel's addresses, as admin.php gets it on an install
     * in /luster/public.
     *
     * @param array<string, mixed> $body
     */
    private function adminPost(string $path, array $body, bool $validToken): Request
    {
        $token = $this->app->getCSRF()->token();
        return new Request([], ['_csrf' => $validToken ? $token : 'wrong'] + $body, [
            'REQUEST_METHOD' => 'POST',
            'REMOTE_ADDR'    => '127.0.0.1',
            'REQUEST_URI'    => '/luster/public' . $path,
            'SCRIPT_NAME'    => '/luster/public/admin.php',
        ]);
    }

    /**
     * What the admin panel does with a request, the way Application::boot() does it:
     * runAdmin()'s middlewares in order, the first Response wins, and then the route.
     */
    private function throughTheAdminPanel(Request $request): Response
    {
        $middlewares = (new \ReflectionMethod(Application::class, 'adminMiddlewares'))->invoke($this->app);
        foreach ($middlewares as $middleware) {
            $result = $middleware->process($request);
            if ($result instanceof Response) {
                return $result;
            }
        }

        (new \ReflectionMethod(Application::class, 'loadRoutes'))->invoke($this->app, 'admin');

        return $this->app->getRouter()->dispatch($request);
    }

    private function controller(): LinkCheckerController
    {
        return new LinkCheckerController($this->app);
    }

    private function affiliateUrl(): string
    {
        return (string) $this->pdo->query('SELECT url FROM lstr_affiliates WHERE id = 5')->fetchColumn();
    }

    public function testUpdatingALinkComesBackToThePageItWasClickedOn(): void
    {
        $this->pdo->quiet("INSERT INTO lstr_affiliates (id, url, link_status, link_redirect_url) VALUES (5, 'https://old.test/', 'redirect', 'https://new.test/')");

        $response = $this->throughTheAdminPanel($this->adminPost('/admin/link-checker/apply-affiliate-redirect',
            ['id' => '5', 'return_to' => '?tab=redirects&aff_page=2&search=moon'], true));

        self::assertSame(self::BASE . '/admin/link-checker?tab=redirects&aff_page=2&search=moon', $response->getRedirectUrl());
        self::assertSame('https://new.test/', $this->affiliateUrl(), 'It was updated');
        self::assertStringStartsWith('Affiliate URL updated', (string) ($_SESSION['lstr_flash_success'] ?? ''));
    }

    public function testAnExpiredFormComesBackToThePageAndChangesNothing(): void
    {
        $this->pdo->quiet("INSERT INTO lstr_affiliates (id, url, link_status, link_redirect_url) VALUES (5, 'https://old.test/', 'redirect', 'https://new.test/')");

        $response = $this->throughTheAdminPanel($this->adminPost('/admin/link-checker/apply-affiliate-redirect',
            ['id' => '5', 'return_to' => '?tab=redirects&aff_page=2&search=moon'], false));

        self::assertSame(self::BASE . '/admin/link-checker?tab=redirects&aff_page=2&search=moon', $response->getRedirectUrl());
        self::assertSame(self::EXPIRED, $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame('https://old.test/', $this->affiliateUrl(), 'Nothing was changed');
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
    }

    public function testEveryLinkCheckerFormComesBackWhenItsTokenIsRefused(): void
    {
        foreach (self::FORM_PAGES as $action => $page) {
            unset($_SESSION['lstr_flash_error']);

            $response = $this->throughTheAdminPanel($this->adminPost('/admin/link-checker/' . $action,
                ['id' => '3', 'listing_id' => '7', 'return_to' => '?tab=dead&status=dead'], false));

            self::assertSame(self::BASE . $page . '?tab=dead&status=dead', $response->getRedirectUrl(), $action);
            self::assertSame(self::EXPIRED, $_SESSION['lstr_flash_error'] ?? null, $action);
        }

        // The Settings page's own two forms send no return_to: back to Settings as it was.
        $response = $this->throughTheAdminPanel($this->adminPost('/admin/link-checker/settings', ['lc_per_page' => '25'], false));
        self::assertSame(self::BASE . '/admin/link-checker/settings', $response->getRedirectUrl());

        // An address with a slash on the end is the same route.
        $response = $this->throughTheAdminPanel($this->adminPost('/admin/link-checker/reset-all/', ['return_to' => ''], false));
        self::assertSame(self::BASE . '/admin/link-checker/settings', $response->getRedirectUrl());
    }

    public function testAnExpiredFormWithABadReturnToComesBackToThePageAlone(): void
    {
        foreach (['//evil.test/x', 'https://evil.test/', "?tab=dead\r\nLocation: https://evil.test/", '?tab=dead#x'] as $returnTo) {
            $response = $this->throughTheAdminPanel($this->adminPost('/admin/link-checker/reset-affiliates', ['return_to' => $returnTo], false));
            self::assertSame(self::BASE . '/admin/link-checker', $response->getRedirectUrl(), $returnTo);
        }

        $response = $this->throughTheAdminPanel($this->adminPost('/admin/link-checker/reset-affiliates', ['return_to' => ['?tab=dead']], false));
        self::assertSame(self::BASE . '/admin/link-checker', $response->getRedirectUrl());
    }

    public function testEverythingElseStillGetsTheForbiddenPage(): void
    {
        // The Link Checker's JSON calls (their scripts read the error) and every other page.
        $paths = ['/admin/link-checker/check-affiliate', '/admin/link-checker/tfl-lookup-joined',
            '/admin/link-checker/scan-member-ajax', '/admin/link-checker', '/admin/settings', '/admin/link-checker/reset-all/extra'];

        foreach ($paths as $path) {
            try {
                $this->throughTheAdminPanel($this->adminPost($path, ['return_to' => '?tab=dead'], false));
                self::fail($path . ' got past a refused token');
            } catch (CsrfException) {
                self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, $path);
            }
        }
    }

    public function testEachActionsOwnTokenCheckComesBackToo(): void
    {
        // CsrfMiddleware refuses a bad token first; each action checks again behind it.
        $actions = ['applyRedirectAffiliate', 'applyRedirectJoined', 'applyTflUrlJoined', 'resetAffiliates',
            'resetJoined', 'scanMembers', 'applyRedirectMember', 'resetMembers'];

        foreach ($actions as $action) {
            $response = $this->controller()->{$action}($this->post(['id' => '3', 'listing_id' => '7', 'return_to' => '?tab=dead&status=dead'], false));
            self::assertSame(self::BASE . '/admin/link-checker?tab=dead&status=dead', $response->getRedirectUrl(), $action);
        }

        self::assertSame(self::BASE . '/admin/link-checker/settings', $this->controller()->resetAll($this->post(['return_to' => ''], false))->getRedirectUrl());
    }

    public function testAnOlderFormWithNoReturnToGoesWhereItAlwaysWent(): void
    {
        self::assertSame(self::BASE . '/admin/link-checker', $this->controller()->applyRedirectMember($this->post(['id' => '3'], false))->getRedirectUrl());
        self::assertSame(self::BASE . '/admin/link-checker', $this->controller()->resetAll($this->post([], false))->getRedirectUrl());
    }

    /** @return array<string, array{0: string}> */
    public static function notAPagesQuery(): array
    {
        return [
            'another site'               => ['//evil.test/x'],
            'a full address'             => ['https://evil.test/'],
            'another admin page'         => ['/admin/members'],
            'a header split'             => ["?tab=dead\r\nLocation: https://evil.test/"],
            'a fragment'                 => ['?tab=dead#x'],
            'far too long'               => ['?q=' . str_repeat('a', 2000)],
            'not text'                   => [''],
        ];
    }

    /** @dataProvider notAPagesQuery */
    public function testAnythingButThePagesOwnQueryIsIgnored(string $returnTo): void
    {
        $body     = $returnTo === '' ? ['return_to' => ['?tab=dead']] : ['return_to' => $returnTo];
        $response = $this->controller()->resetAffiliates($this->post($body, false));

        self::assertSame(self::BASE . '/admin/link-checker', $response->getRedirectUrl());
    }

    public function testThePageSendsItsOwnQuery(): void
    {
        $current = new \ReflectionMethod(LinkCheckerController::class, 'currentQuery');
        $request = static fn(string $uri): Request => new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri]);

        self::assertSame('?tab=dead&mem_page=3', $current->invoke(null, $request('/luster/public/admin/link-checker?tab=dead&mem_page=3')));
        self::assertSame('', $current->invoke(null, $request('/luster/public/admin/link-checker')));
    }

    public function testEveryActionFormCarriesReturnTo(): void
    {
        $root    = dirname(__DIR__, 2) . '/templates/admin/link-checker/';
        $actions = [];
        foreach (['index.php', 'settings.php'] as $file) {
            $source = (string) file_get_contents($root . $file);
            preg_match_all('/<form method="POST" action="<\?= \$b \?>\/admin\/link-checker\/([^"]+)".*?<\/form>/s', $source, $forms, PREG_SET_ORDER);
            self::assertNotEmpty($forms, $file);
            foreach ($forms as [$form, $action]) {
                $actions[] = $action;
                // The Settings page's own two saves already come back to it.
                if ($action === 'settings' || $action === 'save-cron-settings') {
                    continue;
                }
                self::assertStringContainsString('name="return_to" value="<?= View::e($return_to ?? \'\') ?>" data-return-here', $form, $file . ': ' . substr($form, 0, 120));
            }
        }

        // admin.js builds the TFL form; every other one is in the templates, and each is covered above.
        $actions[] = 'apply-tfl-url-joined';
        sort($actions);
        $covered = array_keys(self::FORM_PAGES);
        sort($covered);
        self::assertSame($covered, array_values(array_unique($actions)));
    }
}
