<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What a signed-in admin session keeps of its admin's password, so a new password
 signs out every other browser.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Database;
use Luster\Core\Session;
use Luster\Repositories\SiteSettingsRepo;

/**
 * A fingerprint of the admin's stored password hash, kept in the session when it signs
 * in (AuthController, AuthMiddleware's remember-me cookie). AuthMiddleware compares it
 * with the account's hash on every request, so a new password, set by any path (the
 * Profile, Admin Accounts, a reset link, the old-hash upgrade at sign-in), signs out
 * every session that signed in before it. The session that set a new password keeps
 * going: it's given the new fingerprint (remember()).
 *
 * A session that signed in before Luster kept the fingerprint has none. It's given the
 * account's current one on its next request (AuthMiddleware, the migration page, which an
 * update opens straight after copying the files), but only while no admin's password has
 * changed since (PASSWORD_CHANGED): after a change, it could have signed in with the old
 * password, so it has to sign in again.
 *
 * A SHA-256 of the stored hash, never the hash itself. The session files sit under
 * storage/, next to config/app.php, whose database login already reaches the hash, so
 * the fingerprint tells a reader of those files nothing they couldn't read already.
 */
final class AdminSessionKey
{
    /** The session key it's kept under. */
    public const KEY = 'lstr_admin_key';

    /**
     * The site setting a new password sets (recordPasswordChange()). Once it's there, a
     * session with no fingerprint is never given one.
     */
    public const PASSWORD_CHANGED = 'admin_password_changed';

    public static function of(string $passwordHash): string
    {
        return hash('sha256', 'lstr-admin-session:' . $passwordHash);
    }

    /** Keeps the fingerprint of this password hash in the session. */
    public static function remember(Session $session, string $passwordHash): void
    {
        $session->set(self::KEY, self::of($passwordHash));
    }

    /** Whether the session's fingerprint is this hash's; a session with none matches nothing. */
    public static function matches(Session $session, string $passwordHash): bool
    {
        $kept = $session->get(self::KEY);

        return is_string($kept) && hash_equals($kept, self::of($passwordHash));
    }

    /**
     * Records that an admin's password changed. Written in the same transaction as the
     * new password, so no request sees one without the other.
     *
     * @throws \PDOException when it can't be written; the transaction is then undone.
     */
    public static function recordPasswordChange(Database $db): void
    {
        (new SiteSettingsRepo($db))->setStrict(self::PASSWORD_CHANGED, '1');
    }

    /**
     * Whether a session with no fingerprint may be given the account's current one: only
     * while no password has changed since this version was put in. Read it after the
     * account's hash: a new password saved between the two reads is then seen here.
     *
     * @throws \PDOException when it can't be read.
     */
    public static function takesUnkeyedSessions(Database $db): bool
    {
        return (new SiteSettingsRepo($db))->getStrict(self::PASSWORD_CHANGED) === null;
    }
}
