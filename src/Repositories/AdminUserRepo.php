<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Manages admin user accounts in lstr_admin_users. Covers lookup by ID,
 username, or email; CRUD operations for creating, updating, and deleting
 accounts; and login-related bookkeeping like stamping last_login times,
 incrementing failed-attempt counters, and resetting them on success.
 Passwords are always stored as Argon2id hashes.
*/

declare(strict_types=1);

namespace Luster\Repositories;

use Luster\Core\Database;
use Luster\Models\AdminUser;
use Luster\Support\AdminSessionKey;

/**
 * Data access for the lstr_admin_users table.
 *
 * Provides the minimum surface needed for authentication, password reset,
 * and login-attempt tracking. All queries use prepared statements.
 *
 * Note: the last_login and failed_attempts columns are created by the
 * installer (install.php). See AdminUser::fromRow() for field mapping.
 */
final class AdminUserRepo
{
    public function __construct(private readonly Database $db) {}

    // -----------------------------------------------------------------------
    // Lookups
    // -----------------------------------------------------------------------

    /**
     * Finds an admin user by primary key.
     */
    public function getById(int $id): ?AdminUser
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM lstr_admin_users WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);

        $row = $stmt->fetch();

        return $row !== false ? AdminUser::fromRow($row) : null;
    }

    /**
     * Finds an admin user by username (case-insensitive at the DB collation
     * level — utf8mb4_unicode_ci handles this).
     */
    public function findByUsername(string $username): ?AdminUser
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM lstr_admin_users WHERE username = :username LIMIT 1'
        );
        $stmt->execute(['username' => $username]);

        $row = $stmt->fetch();

        return $row !== false ? AdminUser::fromRow($row) : null;
    }

    /**
     * Finds an admin user by email address.
     */
    public function findByEmail(string $email): ?AdminUser
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM lstr_admin_users WHERE email = :email LIMIT 1'
        );
        $stmt->execute(['email' => $email]);

        $row = $stmt->fetch();

        return $row !== false ? AdminUser::fromRow($row) : null;
    }

    // -----------------------------------------------------------------------
    // Collections
    // -----------------------------------------------------------------------

    /**
     * Returns all admin users ordered by username.
     *
     * @return AdminUser[]
     */
    public function getAll(): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM lstr_admin_users ORDER BY username ASC'
        );
        $stmt->execute();

        return array_map(
            static fn(array $row) => AdminUser::fromRow($row),
            $stmt->fetchAll()
        );
    }

    /**
     * Returns the total number of admin accounts.
     */
    public function count(): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM lstr_admin_users');
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    /**
     * Inserts a new admin user and returns the new primary key.
     *
     * $passwordHash must already be hashed with password_hash(..., PASSWORD_ARGON2ID).
     *
     * @throws \PDOException on duplicate username or email
     */
    public function insert(string $username, string $email, string $passwordHash, ?string $displayName = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lstr_admin_users (username, email, display_name, password)
             VALUES (:username, :email, :display_name, :password)'
        );
        $stmt->execute([
            'username'   => $username,
            'email'      => $email,
            'display_name' => $displayName !== '' ? $displayName : null,
            'password'   => $passwordHash,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Deletes an admin user by primary key.
     */
    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM lstr_admin_users WHERE id = :id'
        );
        return $stmt->execute(['id' => $id]);
    }

    /**
     * Updates the username and email for an admin user.
     */
    public function updateProfile(int $id, string $username, string $email, ?string $displayName = null): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lstr_admin_users SET username = :username, email = :email, display_name = :display_name WHERE id = :id'
        );

        return $stmt->execute([
            'username'   => $username,
            'email'      => $email,
            'display_name' => $displayName !== '' ? $displayName : null,
            'id'         => $id,
        ]);
    }

    /**
     * Saves an admin's account details from the Admin Profile panel or the Admin
     * Accounts editor, and a new password when there is one, as one change.
     *
     * What the old details let in stops working with it:
     *  - A new password or a new email address cancels any reset link that's
     *    still open. A reset link is tied to the account, not to the address it
     *    went to, so an old one could otherwise set a password over the new one.
     *  - A new password signs out every remembered device, this one included, so
     *    a remember-me cookie from before the change can't sign in again. Every
     *    other browser signed in to the account is signed out on its next request
     *    (AdminSessionKey; the change is recorded for the sessions from before
     *    Luster kept a fingerprint).
     *
     * Everything is saved, or nothing is. Leaving the email and password as they
     * were cancels nothing.
     *
     * The reset links are held first, then the account row: the same order the reset
     * page takes them in (AuthController::reset(), the link's row, then the account's),
     * so neither waits on the other forever. A reset in progress holds its link's row
     * until it's done, so this save waits for it and its password wins; a reset that
     * comes after finds no link left to use. The email is compared with the account
     * row read inside the transaction, while it's held: compared before, another save
     * could change it in between, and a link sent to that new address would survive
     * this one putting the old address back.
     *
     * $newPasswordHash must already be hashed with password_hash(..., PASSWORD_ARGON2ID),
     * or be null to keep the current password.
     *
     * @throws \PDOException on a duplicate username or email, or when any part of
     *                       the save fails; nothing is changed then.
     */
    public function saveAccount(
        int $id,
        string $username,
        string $email,
        ?string $displayName,
        ?string $newPasswordHash = null,
    ): void {
        $passwordChanged = $newPasswordHash !== null;

        $this->db->beginTransaction();
        try {
            // Held to the end of the transaction (a locking read on MySQL; SQLite, in
            // the tests, has none): the account's reset links, then the account itself.
            $lock = $this->db->forUpdate();
            $links = $this->db->prepare('SELECT id FROM lstr_password_resets WHERE admin_user_id = :uid' . $lock);
            $links->execute(['uid' => $id]);
            $links->fetchAll();
            $read = $this->db->prepare('SELECT email FROM lstr_admin_users WHERE id = :id' . $lock);
            $read->execute(['id' => $id]);
            $savedEmail   = $read->fetchColumn();
            $emailChanged = $savedEmail === false || (string) $savedEmail !== $email;

            if ($passwordChanged || $emailChanged) {
                $this->db->prepare('DELETE FROM lstr_password_resets WHERE admin_user_id = :uid')
                    ->execute(['uid' => $id]);
            }

            $this->updateProfile($id, $username, $email, $displayName);

            if ($passwordChanged) {
                $this->updatePassword($id, $newPasswordHash);
                $this->db->prepare('DELETE FROM lstr_admin_remember_tokens WHERE admin_user_id = :uid')
                    ->execute(['uid' => $id]);
                AdminSessionKey::recordPasswordChange($this->db);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Sets the password a reset link asked for, only while that link is still there.
     * Returns false, changing nothing, when it's gone.
     *
     * The reset page uses its link (AdminPasswordResetRepo::verifyAndConsume()) and
     * saves the password in one transaction, which is what keeps a change made by
     * saveAccount() at the same moment from being overwritten. This check, in the
     * same statement as the save, is a second guard: an old link that's gone never
     * sets a password.
     *
     * $passwordHash must already be hashed with password_hash(..., PASSWORD_ARGON2ID);
     * $tokenHash is the SHA-256 of the link's token, as lstr_password_resets stores it.
     *
     * Records the change too (AdminSessionKey::recordPasswordChange()): run it inside a
     * transaction, as the reset page does, so the two are saved together.
     */
    public function resetPassword(int $id, string $passwordHash, string $tokenHash): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lstr_admin_users SET password = :password
             WHERE id = :id
               AND EXISTS (SELECT 1 FROM lstr_password_resets
                           WHERE token_hash = :token_hash AND admin_user_id = :uid)'
        );
        $stmt->execute(['password' => $passwordHash, 'id' => $id, 'token_hash' => $tokenHash, 'uid' => $id]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }

        AdminSessionKey::recordPasswordChange($this->db);
        return true;
    }

    /**
     * Replaces the stored password hash for an admin user.
     *
     * $passwordHash must already be hashed with password_hash(..., PASSWORD_ARGON2ID).
     */
    public function updatePassword(int $id, string $passwordHash): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lstr_admin_users SET password = :password WHERE id = :id'
        );

        return $stmt->execute(['password' => $passwordHash, 'id' => $id]);
    }

    /**
     * Stamps the current server timestamp into last_login.
     */
    public function updateLastLogin(int $id): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lstr_admin_users SET last_login = NOW() WHERE id = :id'
        );

        return $stmt->execute(['id' => $id]);
    }

    /**
     * Increments the failed_attempts counter by 1 (used after a bad password).
     */
    public function incrementFailedAttempts(int $id): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lstr_admin_users
             SET failed_attempts = failed_attempts + 1
             WHERE id = :id'
        );

        return $stmt->execute(['id' => $id]);
    }

    /**
     * Resets the failed_attempts counter to 0 (called on successful login).
     */
    public function resetFailedAttempts(int $id): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lstr_admin_users SET failed_attempts = 0 WHERE id = :id'
        );

        return $stmt->execute(['id' => $id]);
    }
}
