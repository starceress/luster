<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\AdminUsersController;
use Luster\Controllers\Admin\AuthController;
use Luster\Controllers\Admin\SettingsController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Middleware\AuthMiddleware;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Changing an admin's email or password, from the Admin Profile panel or the Admin
 * Accounts editor, takes away what the old details let in: a reset link that's
 * still open stops working after a new email or password, and remembered devices
 * have to sign in again after a new password. Before, an old reset link could set
 * a password over the one just chosen, and a copied remember-me cookie kept
 * working.
 *
 * Also covers the Admin Accounts editor refusing every new password: its checks
 * read a password box they were never given, so even a good password was "too
 * short".
 *
 * Runs the real controllers on an in-memory database. The starting password uses
 * cheap Argon2 settings so checking it is quick; the controllers hash new ones
 * with the real settings.
 */
final class AdminCredentialChangeTest extends TestCase
{
    private const CURRENT_PASSWORD = 'Current password 123!';
    private const NEW_PASSWORD     = 'A valid new password 123!';

    private string $root;
    private Application $app;
    private TracingPdo $pdo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_admin_creds_' . uniqid('', true);
        mkdir($this->root . '/config', 0777, true);
        file_put_contents($this->configPath(), '<?php return ' . var_export([
            'app_url' => 'https://luster.test',
        ], true) . ';');

        $this->app = new Application($this->root, $this->configPath());

        $this->pdo = TracingPdo::memory();
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        $this->pdo->exec(
            'CREATE TABLE lstr_admin_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                email TEXT NOT NULL UNIQUE,
                display_name TEXT NULL,
                password TEXT NOT NULL,
                failed_attempts INTEGER NOT NULL DEFAULT 0,
                last_login TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE lstr_password_resets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER NOT NULL,
                token_hash TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                used INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE lstr_admin_remember_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER NOT NULL,
                token_hash TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at TEXT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE lstr_activity_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER NULL,
                action TEXT NOT NULL,
                description TEXT NULL,
                ip_address TEXT NULL
            )'
        );
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        $cheapHash = password_hash(self::CURRENT_PASSWORD, PASSWORD_ARGON2ID, [
            'memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1,
        ]);
        $insert = $this->pdo->prepare(
            'INSERT INTO lstr_admin_users (id, username, email, display_name, password)
             VALUES (:id, :username, :email, :display_name, :password)'
        );
        $insert->execute(['id' => 1, 'username' => 'star', 'email' => 'old@example.com', 'display_name' => 'Star', 'password' => $cheapHash]);
        $insert->execute(['id' => 2, 'username' => 'moon', 'email' => 'moon@example.com', 'display_name' => 'Moon', 'password' => $cheapHash]);

        $_SESSION = ['lstr_admin_id' => 1];
        $_COOKIE  = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_COOKIE  = [];
        unlink($this->configPath());
        rmdir($this->root . '/config');
        rmdir($this->root);
    }

    // --- Admin Accounts editor: saving a new password at all

    public function testAdminAccountsSavesAGoodNewPassword(): void
    {
        $response = $this->saveAdminAccount(1, ['new_password' => self::NEW_PASSWORD, 'new_password_confirm' => self::NEW_PASSWORD]);

        self::assertStringEndsWith('/admin/settings#panel-accounts', (string) $response->getRedirectUrl());
        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->storedHash(1)));
    }

    public function testAdminAccountsRefusesAShortPassword(): void
    {
        $before   = $this->storedHash(1);
        $response = $this->saveAdminAccount(1, ['new_password' => 'too short', 'new_password_confirm' => 'too short']);

        self::assertStringEndsWith('/admin/admin-users/1/edit', (string) $response->getRedirectUrl());
        self::assertStringContainsString('at least 12 characters', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame($before, $this->storedHash(1));
    }

    public function testAdminAccountsRefusesAnOverlongPassword(): void
    {
        $long     = str_repeat('a', 256);
        $before   = $this->storedHash(1);
        $response = $this->saveAdminAccount(1, ['new_password' => $long, 'new_password_confirm' => $long]);

        self::assertStringEndsWith('/admin/admin-users/1/edit', (string) $response->getRedirectUrl());
        self::assertSame($before, $this->storedHash(1));
    }

    public function testAdminAccountsRefusesPasswordsThatDontMatch(): void
    {
        $before   = $this->storedHash(1);
        $response = $this->saveAdminAccount(1, ['new_password' => self::NEW_PASSWORD, 'new_password_confirm' => self::NEW_PASSWORD . 'x']);

        self::assertStringEndsWith('/admin/admin-users/1/edit', (string) $response->getRedirectUrl());
        self::assertSame('Passwords do not match.', $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame($before, $this->storedHash(1));
    }

    public function testAdminAccountsBlankPasswordSavesTheRestAndCancelsNothing(): void
    {
        $before = $this->storedHash(1);
        $this->addResetLink(1, 'open-link');
        $this->addRememberedDevice(1, 'device-token');

        $response = $this->saveAdminAccount(1, ['display_name' => 'Star Renamed']);

        self::assertStringEndsWith('/admin/settings#panel-accounts', (string) $response->getRedirectUrl());
        self::assertSame('Star Renamed', $this->pdo->query('SELECT display_name FROM lstr_admin_users WHERE id = 1')->fetchColumn());
        self::assertSame($before, $this->storedHash(1));
        self::assertSame(1, $this->resetLinkCount(1));
        self::assertSame(1, $this->rememberedDeviceCount(1));
    }

    public function testAdminAccountsRefusesAnEmailAnotherAdminHas(): void
    {
        $response = $this->saveAdminAccount(1, ['email' => 'moon@example.com']);

        self::assertStringEndsWith('/admin/admin-users/1/edit', (string) $response->getRedirectUrl());
        self::assertSame('old@example.com', $this->storedEmail(1));
    }

    // --- Admin Accounts editor: what a new password or email takes away

    public function testAdminAccountsNewPasswordCancelsThatAccountsLinksAndDevicesOnly(): void
    {
        $this->addResetLink(2, 'moon-link');
        $this->addRememberedDevice(2, 'moon-device');
        $this->addResetLink(1, 'star-link');
        $this->addRememberedDevice(1, 'star-device');

        $this->saveAdminAccount(2, [
            'username' => 'moon', 'email' => 'moon@example.com', 'display_name' => 'Moon',
            'new_password' => self::NEW_PASSWORD, 'new_password_confirm' => self::NEW_PASSWORD,
        ]);

        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->storedHash(2)));
        self::assertSame(0, $this->resetLinkCount(2));
        self::assertSame(0, $this->rememberedDeviceCount(2));
        self::assertSame(1, $this->resetLinkCount(1), 'another admin\'s reset link is left alone');
        self::assertSame(1, $this->rememberedDeviceCount(1), 'another admin\'s devices are left alone');
    }

    public function testAdminAccountsNewEmailCancelsResetLinksButKeepsDevices(): void
    {
        $this->addResetLink(1, 'open-link');
        $this->addRememberedDevice(1, 'device-token');

        $this->saveAdminAccount(1, ['email' => 'new@example.com']);

        self::assertSame('new@example.com', $this->storedEmail(1));
        self::assertSame(0, $this->resetLinkCount(1));
        self::assertSame(1, $this->rememberedDeviceCount(1));
    }

    // --- Admin Profile panel

    public function testProfileNewEmailAndPasswordStopAnOldResetLinkFromWorking(): void
    {
        $this->addResetLink(1, 'link-sent-to-old-address');
        $this->addRememberedDevice(1, 'copied-cookie-token');

        $response = $this->saveProfile([
            'admin_email'            => 'new@example.com',
            'admin_current_password' => self::CURRENT_PASSWORD,
            'admin_new_password'     => self::NEW_PASSWORD,
            'admin_confirm_password' => self::NEW_PASSWORD,
        ]);

        self::assertStringEndsWith('/admin/settings', (string) $response->getRedirectUrl());
        self::assertSame('new@example.com', $this->storedEmail(1));
        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->storedHash(1)));
        self::assertSame(0, $this->resetLinkCount(1));
        self::assertSame(0, $this->rememberedDeviceCount(1));

        // The old link, used afterwards, is turned away and changes nothing.
        $reset = (new AuthController($this->app))->reset($this->post([
            'new_password'         => 'Somebody else 456!',
            'new_password_confirm' => 'Somebody else 456!',
        ]), ['token' => 'link-sent-to-old-address']);

        self::assertStringEndsWith('/admin/forgot', (string) $reset->getRedirectUrl());
        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->storedHash(1)));
    }

    public function testAResetThatUsedItsLinkJustBeforeARecoveryCantPutItsPasswordBack(): void
    {
        $this->addResetLink(1, 'link-in-flight');

        // The reset page has used its link but not saved its password yet when the
        // admin changes the email and password from the Admin Profile panel. On MySQL
        // the reset's transaction makes the profile save wait for it (checked on a real
        // MariaDB server, both orders, REPEATABLE READ and READ COMMITTED). SQLite can't
        // run two transactions at once on one connection, so here they're off and the
        // two interleave one statement at a time: what's left is the second guard,
        // AdminUserRepo::resetPassword() saving only while the link is still there.
        $this->pdo->noTransactions = true;
        $this->pdo->beforeStatement = function (string $sql): void {
            if (preg_match('/^\s*UPDATE lstr_admin_users SET password/', $sql) !== 1) {
                return;
            }
            $this->pdo->beforeStatement = null;
            $recovery = $this->saveProfile([
                'admin_email'            => 'new@example.com',
                'admin_current_password' => self::CURRENT_PASSWORD,
                'admin_new_password'     => self::NEW_PASSWORD,
                'admin_confirm_password' => self::NEW_PASSWORD,
            ]);
            self::assertStringEndsWith('/admin/settings', (string) $recovery->getRedirectUrl());
        };

        $reset = (new AuthController($this->app))->reset($this->post([
            'new_password'         => 'Old link password 456!',
            'new_password_confirm' => 'Old link password 456!',
        ]), ['token' => 'link-in-flight']);

        self::assertNull($this->pdo->beforeStatement, 'the recovery ran in between');
        self::assertStringEndsWith('/admin/forgot', (string) $reset->getRedirectUrl());
        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->storedHash(1)), 'the recovery password stands');
        self::assertFalse(password_verify('Old link password 456!', $this->storedHash(1)));
        self::assertSame('new@example.com', $this->storedEmail(1));
    }

    public function testAnOrdinaryResetStillSetsThePasswordAndItsLinkCantBeUsedAgain(): void
    {
        $this->addResetLink(1, 'good-link');
        $this->addRememberedDevice(1, 'device-token');

        $reset = (new AuthController($this->app))->reset($this->post([
            'new_password'         => 'Reset password 789!',
            'new_password_confirm' => 'Reset password 789!',
        ]), ['token' => 'good-link']);

        self::assertStringEndsWith('/admin/login', (string) $reset->getRedirectUrl());
        self::assertTrue(password_verify('Reset password 789!', $this->storedHash(1)));
        self::assertSame(0, $this->rememberedDeviceCount(1));

        $again = (new AuthController($this->app))->reset($this->post([
            'new_password'         => 'Another password 789!',
            'new_password_confirm' => 'Another password 789!',
        ]), ['token' => 'good-link']);
        self::assertStringEndsWith('/admin/forgot', (string) $again->getRedirectUrl());
        self::assertTrue(password_verify('Reset password 789!', $this->storedHash(1)));
    }

    public function testASaveThatOverlapsAnEmailChangeStillCancelsTheNewAddresssLink(): void
    {
        // Save A only renames the admin; its form still holds old@example.com. Just as A
        // starts its transaction, save B changes the email and a reset link goes to the
        // new address. A then puts the old address back, which is a change from what's
        // saved now, so B's link must stop working. (A compared the email before its
        // transaction once, so it saw no change and left the link.)
        $this->pdo->beforeBegin = function (): void {
            $this->saveProfile(['admin_email' => 'new@example.com']);
            $this->addResetLink(1, 'link-for-new-address');
        };

        $this->saveProfile(['admin_display_name' => 'Star Renamed']);

        self::assertNull($this->pdo->beforeBegin, 'save B ran in between');
        self::assertSame('old@example.com', $this->storedEmail(1));
        self::assertSame(0, $this->resetLinkCount(1), 'the new address\x27s link is cancelled');

        $reset = (new AuthController($this->app))->reset($this->post([
            'new_password'         => 'Mailbox link password 456!',
            'new_password_confirm' => 'Mailbox link password 456!',
        ]), ['token' => 'link-for-new-address']);
        self::assertStringEndsWith('/admin/forgot', (string) $reset->getRedirectUrl());
        self::assertTrue(password_verify(self::CURRENT_PASSWORD, $this->storedHash(1)));
    }

    public function testResetAndAccountChangesTakeTheLinkBeforeTheAccountInOneTransaction(): void
    {
        // What makes the two safe on MySQL when they happen at once: the reset uses its
        // link, saves the password and signs devices out in one transaction, and an
        // email or password change deletes the links before it touches the account, so
        // both take the link's row first and one waits for the other.
        $this->addResetLink(1, 'good-link');
        (new AuthController($this->app))->reset($this->post([
            'new_password'         => 'Reset password 789!',
            'new_password_confirm' => 'Reset password 789!',
        ]), ['token' => 'good-link']);
        $reset = self::fromBegin($this->pdo->statements);

        $this->pdo->statements = [];
        $this->saveProfile([
            'admin_email'            => 'new@example.com',
            'admin_current_password' => 'Reset password 789!',
            'admin_new_password'     => self::NEW_PASSWORD,
            'admin_confirm_password' => self::NEW_PASSWORD,
        ]);
        $save = self::fromBegin($this->pdo->statements);

        self::assertSame(['BEGIN', 'use the link', 'save the password', 'sign out devices', 'COMMIT'], $reset);
        self::assertSame(['BEGIN', 'hold links', 'read the account', 'cancel links', 'save the account', 'save the password', 'sign out devices', 'COMMIT'], $save);
    }

    /**
     * The writes from the first BEGIN on, named. The expired-link cleanup inside
     * verifyAndConsume() and plain reads are left out.
     *
     * @param list<string> $statements
     * @return list<string>
     */
    private static function fromBegin(array $statements): array
    {
        $names = [
            '/^UPDATE lstr_password_resets\s+SET used = 1/'     => 'use the link',
            '/^UPDATE lstr_admin_users SET password/'           => 'save the password',
            '/^DELETE FROM lstr_admin_remember_tokens/'         => 'sign out devices',
            '/^DELETE FROM lstr_password_resets WHERE admin_user_id/' => 'cancel links',
            '/^UPDATE lstr_admin_users SET username/'           => 'save the account',
            '/^SELECT id FROM lstr_password_resets WHERE admin_user_id/' => 'hold links',
            '/^SELECT email FROM lstr_admin_users WHERE id/'    => 'read the account',
        ];
        $named = [];
        $begun = false;
        foreach ($statements as $sql) {
            $sql = trim($sql);
            if ($sql === 'BEGIN') {
                $begun = true;
            }
            if (!$begun) {
                continue;
            }
            if ($sql === 'BEGIN' || $sql === 'COMMIT' || $sql === 'ROLLBACK') {
                $named[] = $sql;
                continue;
            }
            foreach ($names as $pattern => $name) {
                if (preg_match($pattern, $sql) === 1) {
                    $named[] = $name;
                }
            }
        }

        return $named;
    }

    public function testProfileNewPasswordStopsAnOldRememberMeCookieFromSigningIn(): void
    {
        $this->addRememberedDevice(1, 'copied-cookie-token');

        $this->saveProfile([
            'admin_current_password' => self::CURRENT_PASSWORD,
            'admin_new_password'     => self::NEW_PASSWORD,
            'admin_confirm_password' => self::NEW_PASSWORD,
        ]);

        self::assertSame(0, $this->resetLinkCount(1));
        self::assertSame(0, $this->rememberedDeviceCount(1));

        // A browser with no session and the old cookie is sent to the login page.
        $_SESSION = [];
        $_COOKIE  = ['lstr_remember' => '1:copied-cookie-token'];
        $middleware = new AuthMiddleware($this->app->getSession(), '/admin/login', [], $this->app->getDatabase());
        $result     = $middleware->process(new Request([], [], ['REQUEST_URI' => '/admin/dashboard', 'REQUEST_METHOD' => 'GET'], [], []));

        self::assertInstanceOf(Response::class, $result);
        self::assertSame('/admin/login', $result->getRedirectUrl());
        self::assertArrayNotHasKey('lstr_admin_id', $_SESSION);
    }

    public function testProfileNewEmailAloneCancelsResetLinksButKeepsDevices(): void
    {
        $this->addResetLink(1, 'open-link');
        $this->addRememberedDevice(1, 'device-token');

        $this->saveProfile(['admin_email' => 'new@example.com']);

        self::assertSame('new@example.com', $this->storedEmail(1));
        self::assertSame(0, $this->resetLinkCount(1));
        self::assertSame(1, $this->rememberedDeviceCount(1));
    }

    public function testProfileSavedWithNoNewEmailOrPasswordCancelsNothing(): void
    {
        $this->addResetLink(1, 'open-link');
        $this->addRememberedDevice(1, 'device-token');

        $this->saveProfile(['admin_display_name' => 'Star Renamed']);

        self::assertSame(1, $this->resetLinkCount(1));
        self::assertSame(1, $this->rememberedDeviceCount(1));
    }

    public function testProfileSaveThatCantSignOutDevicesChangesNothing(): void
    {
        $before = $this->storedHash(1);
        $this->addResetLink(1, 'open-link');
        $this->addRememberedDevice(1, 'device-token');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_device_delete BEFORE DELETE ON lstr_admin_remember_tokens
             BEGIN SELECT RAISE(ABORT, 'injected failure'); END"
        );

        $response = $this->saveProfile([
            'admin_email'            => 'new@example.com',
            'admin_current_password' => self::CURRENT_PASSWORD,
            'admin_new_password'     => self::NEW_PASSWORD,
            'admin_confirm_password' => self::NEW_PASSWORD,
        ]);

        self::assertStringEndsWith('/admin/settings#panel-admin', (string) $response->getRedirectUrl());
        self::assertStringContainsString('nothing was changed', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertSame('old@example.com', $this->storedEmail(1));
        self::assertSame($before, $this->storedHash(1));
        self::assertSame(1, $this->resetLinkCount(1));
        self::assertSame(1, $this->rememberedDeviceCount(1));
        self::assertFalse($this->pdo->inTransaction());
    }

    // --- Helpers

    /** @param array<string, string> $changes */
    private function saveAdminAccount(int $id, array $changes): Response
    {
        $current = $this->pdo->query('SELECT username, email, display_name FROM lstr_admin_users WHERE id = ' . $id)->fetch();
        $fields  = array_merge([
            'username'             => (string) $current['username'],
            'email'                => (string) $current['email'],
            'display_name'         => (string) $current['display_name'],
            'new_password'         => '',
            'new_password_confirm' => '',
        ], $changes);

        return (new AdminUsersController($this->app))->edit($this->post($fields), ['id' => (string) $id]);
    }

    /** @param array<string, string> $changes */
    private function saveProfile(array $changes): Response
    {
        $fields = array_merge([
            'admin_username'         => 'star',
            'admin_email'            => 'old@example.com',
            'admin_display_name'     => 'Star',
            'admin_current_password' => '',
            'admin_new_password'     => '',
            'admin_confirm_password' => '',
        ], $changes);

        return (new SettingsController($this->app))->updateProfile($this->post($fields), []);
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): Request
    {
        return new Request([], $fields, [
            'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test',
        ], [], []);
    }

    private function addResetLink(int $adminId, string $rawToken): void
    {
        $this->pdo->prepare('INSERT INTO lstr_password_resets (admin_user_id, token_hash, expires_at) VALUES (:uid, :hash, :expires)')
            ->execute(['uid' => $adminId, 'hash' => hash('sha256', $rawToken), 'expires' => date('Y-m-d H:i:s', time() + 3600)]);
    }

    private function addRememberedDevice(int $adminId, string $rawToken): void
    {
        $this->pdo->prepare('INSERT INTO lstr_admin_remember_tokens (admin_user_id, token_hash, expires_at) VALUES (:uid, :hash, :expires)')
            ->execute(['uid' => $adminId, 'hash' => hash('sha256', $rawToken), 'expires' => date('Y-m-d H:i:s', time() + 86400)]);
    }

    private function resetLinkCount(int $adminId): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_password_resets WHERE admin_user_id = ' . $adminId)->fetchColumn();
    }

    private function rememberedDeviceCount(int $adminId): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_admin_remember_tokens WHERE admin_user_id = ' . $adminId)->fetchColumn();
    }

    private function storedHash(int $adminId): string
    {
        return (string) $this->pdo->query('SELECT password FROM lstr_admin_users WHERE id = ' . $adminId)->fetchColumn();
    }

    private function storedEmail(int $adminId): string
    {
        return (string) $this->pdo->query('SELECT email FROM lstr_admin_users WHERE id = ' . $adminId)->fetchColumn();
    }

    private function configPath(): string
    {
        return $this->root . '/config/app.php';
    }
}
