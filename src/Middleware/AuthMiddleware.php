<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin authentication middleware. Checks every admin route for an
 active session before the request reaches the controller. A small
 set of exempt paths (login, forgot-password, reset) bypass the
 check. When no session exists but a remember-me cookie is present,
 the middleware validates it against the database, rotates the token,
 and restores the session transparently. A session whose admin was
 deleted, or whose password changed after it signed in, is signed out.
*/

declare(strict_types=1);

namespace Luster\Middleware;

use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Session;
use Luster\Support\AdminSessionKey;

/**
 * Admin authentication gate — runs before every admin controller action.
 *
 * Exempt paths (login, forgot-password, reset) bypass the check and are
 * compared as exact matches; entries ending in '/' are treated as prefix matches.
 * When a valid remember-me cookie is found, the token is validated against the
 * DB, rotated, and the session is restored so the admin can continue seamlessly.
 */
final class AuthMiddleware
{
    public function __construct(
        private readonly Session   $session,
        private readonly string    $loginUrl,
        private readonly array     $exemptPaths = [],
        private readonly ?Database $db = null,
    ) {}

    /**
     * Returns null to continue, or a redirect Response to the login page.
     *
     * Checks the session first; if no admin session exists, attempts a
     * remember-me cookie validation before giving up.
     */
    public function process(Request $request): ?Response
    {
        $path = $request->path();

        foreach ($this->exemptPaths as $exempt) {
            if ($path === $exempt) {
                return null;
            }
            // Trailing-slash entries are treated as prefix matches
            if (str_ends_with($exempt, '/') && str_starts_with($path, $exempt)) {
                return null;
            }
        }

        if (!$this->session->has('lstr_admin_id')) {
            if ($this->db !== null && $this->tryRememberMe()) {
                return null;
            }
            return Response::redirect($this->loginUrl);
        }

        // The session trusts lstr_admin_id blindly, so a session opened before the
        // account was deleted (e.g. by another admin), or before its password was
        // changed, would otherwise stay valid until it expires. Both are checked on
        // every request (AdminSessionKey).
        if ($this->db !== null) {
            $hash = $this->passwordHash((int) $this->session->get('lstr_admin_id'));
            if ($hash === null || !$this->fingerprintFits($hash)) {
                $this->session->destroy();
                return Response::redirect($this->loginUrl);
            }
        }

        return null;
    }

    /**
     * Whether the session's fingerprint is this hash's. A session with none signed in
     * before sessions kept one: it keeps this hash's from now on, unless a password has
     * changed since (AdminSessionKey::takesUnkeyedSessions(), read after the hash), as it
     * could have signed in with the old one.
     */
    private function fingerprintFits(string $hash): bool
    {
        if ($this->session->has(AdminSessionKey::KEY)) {
            return AdminSessionKey::matches($this->session, $hash);
        }

        try {
            if (!AdminSessionKey::takesUnkeyedSessions($this->db)) {
                return false;
            }
        } catch (\PDOException) {
            return false;
        }

        AdminSessionKey::remember($this->session, $hash);
        return true;
    }

    /** The admin's stored password hash, or null when the account is gone. */
    private function passwordHash(int $id): ?string
    {
        $stmt = $this->db->prepare('SELECT password FROM lstr_admin_users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $hash = $stmt->fetchColumn();

        return $hash === false ? null : (string) $hash;
    }

    /**
     * Attempts to authenticate via the lstr_remember cookie.
     *
     * Validates the stored SHA-256 token hash, then performs a compare-and-swap
     * update to rotate the token so concurrent requests can't replay the same
     * cookie. Regenerates the session and writes the admin identity keys on
     * success. Returns false if the cookie is absent, malformed, expired, or
     * already rotated by a concurrent request.
     */
    private function tryRememberMe(): bool
    {
        $cookie = (string) ($_COOKIE['lstr_remember'] ?? '');
        if ($cookie === '' || !str_contains($cookie, ':')) {
            return false;
        }

        [$userIdStr, $rawToken] = explode(':', $cookie, 2);
        $userId = (int) $userIdStr;
        if ($userId <= 0 || $rawToken === '') {
            return false;
        }

        $tokenHash = hash('sha256', $rawToken);

        try {
            $stmt = $this->db->prepare(
                'SELECT rt.id, u.username, u.email, u.display_name, u.password
                 FROM lstr_admin_remember_tokens rt
                 JOIN lstr_admin_users u ON u.id = rt.admin_user_id
                 WHERE rt.admin_user_id = :uid
                   AND rt.token_hash    = :hash
                   AND rt.expires_at    > NOW()
                 LIMIT 1'
            );
            $stmt->execute(['uid' => $userId, 'hash' => $tokenHash]);
            $row = $stmt->fetch();
        } catch (\PDOException $e) {
            // DB missing or tables not yet created (e.g. fresh reinstall).
            // Expire the stale cookie so future requests don't keep hitting this path.
            setcookie('lstr_remember', '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
            return false;
        }

        if ($row === false) {
            return false;
        }

        // Rotate the token — invalidates the old cookie immediately so a copied
        // cookie cannot be reused. One active token per admin is intentional.
        $newRawToken  = bin2hex(random_bytes(32));
        $newTokenHash = hash('sha256', $newRawToken);
        $newExpiresAt = $this->db->expiresIn(86400 * 30);

        // Compare-and-swap: include the old hash so a concurrent request that
        // already rotated (rowCount = 0) does not silently succeed here.
        // Try with last_used_at first (Migration 96+); fall back to the
        // original two-column UPDATE on pre-migration installs.
        try {
            $updateStmt = $this->db->prepare(
                'UPDATE lstr_admin_remember_tokens
                 SET token_hash = :hash, expires_at = :expires, last_used_at = NOW()
                 WHERE id = :id AND token_hash = :old_hash'
            );
            $updateStmt->execute([
                'hash'     => $newTokenHash,
                'expires'  => $newExpiresAt,
                'id'       => (int) $row['id'],
                'old_hash' => $tokenHash,
            ]);
        } catch (\PDOException) {
            // last_used_at column absent (pre-M96) — retry without it.
            $updateStmt = $this->db->prepare(
                'UPDATE lstr_admin_remember_tokens
                 SET token_hash = :hash, expires_at = :expires
                 WHERE id = :id AND token_hash = :old_hash'
            );
            $updateStmt->execute([
                'hash'     => $newTokenHash,
                'expires'  => $newExpiresAt,
                'id'       => (int) $row['id'],
                'old_hash' => $tokenHash,
            ]);
        }

        if ($updateStmt->rowCount() === 0) {
            // A concurrent request rotated the token first; this cookie is stale.
            return false;
        }

        setcookie('lstr_remember', $userId . ':' . $newRawToken, [
            'expires'  => time() + 86400 * 30,
            'path'     => '/',
            'httponly' => true,
            'secure'   => Request::detectHttps(),
            'samesite' => 'Strict',
        ]);

        $this->session->regenerate();
        $this->session->set('lstr_admin_id',           $userId);
        $this->session->set('lstr_admin_username',     (string) $row['username']);
        $this->session->set('lstr_admin_email',        (string) $row['email']);
        $this->session->set('lstr_admin_display_name', (string) ($row['display_name'] ?? ''));
        AdminSessionKey::remember($this->session, (string) $row['password']);
        return true;
    }
}
