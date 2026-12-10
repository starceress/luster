<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Session;
use Luster\Middleware\AuthMiddleware;
use Luster\Support\AdminSessionKey;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Session is started in setUp() and destroyed in tearDown() so each test
 * gets a clean slate (mirrors CSRFTest — Session::start() is safe in CLI).
 */
final class AuthMiddlewareTest extends TestCase
{
    private const ADMIN_DDL = <<<SQL
CREATE TABLE lstr_admin_users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL,
    password TEXT NOT NULL DEFAULT ''
);
CREATE TABLE lstr_site_settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT NULL
)
SQL;

    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session();
        $this->session->start();
    }

    protected function tearDown(): void
    {
        if ($this->session->isStarted()) {
            $this->session->destroy();
        }
        parent::tearDown();
    }

    private function makeDb(): Database
    {
        $db = SqliteDatabase::make(self::ADMIN_DDL);
        $db->pdo()->prepare('INSERT INTO lstr_admin_users (id, username, password) VALUES (?, ?, ?)')
            ->execute([1, 'star', 'hash-at-sign-in']);
        return $db;
    }

    /** A new password for admin 1, as a save in another browser leaves it. */
    private static function setPassword(Database $db, string $hash): void
    {
        $db->pdo()->prepare('UPDATE lstr_admin_users SET password = ? WHERE id = ?')->execute([$hash, 1]);
    }

    /** What a new password records (AdminSessionKey::recordPasswordChange()). */
    private static function recordPasswordChange(Database $db): void
    {
        $db->pdo()->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')
            ->execute([AdminSessionKey::PASSWORD_CHANGED, '1']);
    }

    private function makeRequest(string $path = '/admin/dashboard'): Request
    {
        return new Request([], [], ['REQUEST_URI' => $path, 'REQUEST_METHOD' => 'GET'], [], []);
    }

    public function testAllowsRequestWhenAdminStillExists(): void
    {
        $this->session->set('lstr_admin_id', 1);
        $middleware = new AuthMiddleware($this->session, '/admin/login', [], $this->makeDb());

        self::assertNull($middleware->process($this->makeRequest()));
    }

    public function testAllowsASessionThatSignedInWithThePasswordTheAccountStillHas(): void
    {
        $this->session->set('lstr_admin_id', 1);
        AdminSessionKey::remember($this->session, 'hash-at-sign-in');
        $middleware = new AuthMiddleware($this->session, '/admin/login', [], $this->makeDb());

        self::assertNull($middleware->process($this->makeRequest()));
    }

    public function testSignsOutASessionWhosePasswordChangedAfterItSignedIn(): void
    {
        $db = $this->makeDb();
        $this->session->set('lstr_admin_id', 1);
        AdminSessionKey::remember($this->session, 'hash-at-sign-in');
        self::setPassword($db, 'a-new-hash');

        $result = (new AuthMiddleware($this->session, '/admin/login', [], $db))->process($this->makeRequest());

        self::assertInstanceOf(Response::class, $result);
        self::assertSame('/admin/login', $result->getRedirectUrl());
        self::assertFalse($this->session->has('lstr_admin_id'));
    }

    public function testASessionFromBeforeTheFingerprintKeepsTheCurrentOneFromThenOn(): void
    {
        $db = $this->makeDb();
        $this->session->set('lstr_admin_id', 1);
        $middleware = new AuthMiddleware($this->session, '/admin/login', [], $db);

        self::assertNull($middleware->process($this->makeRequest()), 'Signed in before the update: it stays signed in');
        self::assertSame(AdminSessionKey::of('hash-at-sign-in'), $this->session->get(AdminSessionKey::KEY));

        self::setPassword($db, 'a-new-hash');
        self::assertInstanceOf(Response::class, $middleware->process($this->makeRequest()), 'A later new password signs it out');
        self::assertFalse($this->session->has('lstr_admin_id'));
    }

    public function testASessionFromBeforeTheFingerprintIsSignedOutOnceAPasswordHasChanged(): void
    {
        $db = $this->makeDb();
        self::recordPasswordChange($db);
        $this->session->set('lstr_admin_id', 1);

        $result = (new AuthMiddleware($this->session, '/admin/login', [], $db))->process($this->makeRequest());

        self::assertInstanceOf(Response::class, $result, 'It could have signed in with the old password');
        self::assertSame('/admin/login', $result->getRedirectUrl());
        self::assertFalse($this->session->has('lstr_admin_id'));
    }

    public function testASessionFromBeforeTheFingerprintIsSignedOutWhenTheChangeCantBeRead(): void
    {
        $db = $this->makeDb();
        $db->pdo()->exec('DROP TABLE lstr_site_settings');
        $this->session->set('lstr_admin_id', 1);

        $result = (new AuthMiddleware($this->session, '/admin/login', [], $db))->process($this->makeRequest());

        self::assertInstanceOf(Response::class, $result);
        self::assertFalse($this->session->has('lstr_admin_id'));
    }

    public function testASessionWithTheFingerprintKeepsGoingAfterAnotherPasswordChange(): void
    {
        $db = $this->makeDb();
        self::recordPasswordChange($db);
        $this->session->set('lstr_admin_id', 1);
        AdminSessionKey::remember($this->session, 'hash-at-sign-in');

        self::assertNull((new AuthMiddleware($this->session, '/admin/login', [], $db))->process($this->makeRequest()));
    }

    public function testRedirectsAndDestroysSessionWhenAdminWasDeleted(): void
    {
        $this->session->set('lstr_admin_id', 999);
        $middleware = new AuthMiddleware($this->session, '/admin/login', [], $this->makeDb());

        $result = $middleware->process($this->makeRequest());

        self::assertInstanceOf(Response::class, $result);
        self::assertFalse($this->session->has('lstr_admin_id'));
    }

    public function testExemptPathBypassesTheDeletedAdminCheck(): void
    {
        $this->session->set('lstr_admin_id', 999);
        $middleware = new AuthMiddleware($this->session, '/admin/login', ['/admin/login'], $this->makeDb());

        self::assertNull($middleware->process($this->makeRequest('/admin/login')));
    }

    public function testSkipsExistenceCheckWhenNoDatabaseInjected(): void
    {
        $this->session->set('lstr_admin_id', 999);
        $middleware = new AuthMiddleware($this->session, '/admin/login', [], null);

        // No db to verify against — falls back to trusting the session, as before.
        self::assertNull($middleware->process($this->makeRequest()));
    }

    public function testRedirectsToLoginWhenNoSessionAndNoRememberCookie(): void
    {
        $middleware = new AuthMiddleware($this->session, '/admin/login', [], $this->makeDb());

        self::assertInstanceOf(Response::class, $middleware->process($this->makeRequest()));
    }
}
