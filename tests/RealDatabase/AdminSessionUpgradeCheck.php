<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Support\AdminSessionKey;
use RuntimeException;

/**
 * Updating a real install from v1.0.0-7, the last release before admin sessions kept their
 * password's fingerprint (AdminSessionKey), with the admin signed in in three browsers:
 *
 * - the browser the old version signed in runs the real migration page, as an update opens
 *   it straight after copying the files, and then opens the admin pages;
 * - a new password from the Profile, saved in a browser that signed in after the update,
 *   is recorded, and that browser keeps going, on the admin pages and the migration page;
 * - a browser the old version signed in and that wasn't used since is then refused by the
 *   migration page, for a GET and for a POST with the page's own token, and nothing runs;
 *   it's sent to sign in on the admin pages too;
 * - so is the browser that ran the update, which signed in with the old password.
 */
final class AdminSessionUpgradeCheck
{
    private const NEW_PASSWORD = 'a-new-long-throwaway-password';

    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('Admin sessions: updating from v1.0.0-7, then a new password');

        $site->useCodeFrom('v1.0.0-7');
        $site->startWebServer();
        $site->runInstaller();
        $site->logIn();
        $updater = $site->browser;
        $idle    = self::signedIn($site);
        // The old version's migration page gives this browser its token; it isn't used again
        // until after the new password.
        $idle->get('/public/migrate/');

        $site->useCurrentCode();
        $run = $site->runMigrations();
        $report->check('the browser the old version signed in runs the migration page', $run['applied'] >= 1 && $run['errors'] === [],
            "applied {$run['applied']}, errors: " . implode(' | ', $run['errors']));
        $report->check('and then opens the admin pages', self::admitted($updater));
        $updater->get('/public/migrate/');

        $changer = self::signedIn($site);
        $changer->get('/public/admin/settings');
        $changer->post('/public/admin/settings/profile', [
            'admin_username'         => LusterSite::ADMIN_USER,
            'admin_email'            => (string) $site->value('SELECT email FROM lstr_admin_users WHERE username = ?', [LusterSite::ADMIN_USER]),
            'admin_display_name'     => (string) $site->value('SELECT display_name FROM lstr_admin_users WHERE username = ?', [LusterSite::ADMIN_USER]),
            'admin_current_password' => LusterSite::ADMIN_PASSWORD,
            'admin_new_password'     => self::NEW_PASSWORD,
            'admin_confirm_password' => self::NEW_PASSWORD,
        ]);
        $hash = (string) $site->value('SELECT password FROM lstr_admin_users WHERE username = ?', [LusterSite::ADMIN_USER]);
        $report->check('the Profile saves the new password and records the change',
            password_verify(self::NEW_PASSWORD, $hash)
                && $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?', [AdminSessionKey::PASSWORD_CHANGED]) === '1');
        $report->check('the browser that saved it keeps going on the admin pages', self::admitted($changer));
        $page = $changer->get('/public/migrate/');
        $report->check('and on the migration page', $page->status === 200 && $page->contains('Run Migrations'), $page->excerpt());

        // As on a site where a migration is still to run: a refused browser mustn't run it.
        $site->pdo()->prepare('DELETE FROM lstr_migrations WHERE migration_number = ?')->execute([126]);

        $page = $idle->post('/public/migrate/');
        $report->check('a browser the old version signed in, unused since, is refused by the migration page (POST, with its token)',
            $page->status === 403 && $page->contains('Access Denied'), $page->status . ' ' . $page->excerpt());
        $report->check('and nothing runs',
            (int) $site->value('SELECT COUNT(*) FROM lstr_migrations WHERE migration_number = ?', [126]) === 0);
        $page = $idle->get('/public/migrate/');
        $report->check('it stays refused (GET)', $page->status === 403 && $page->contains('Access Denied'), $page->status . ' ' . $page->excerpt());
        $report->check('and the admin pages send it to sign in', !self::admitted($idle));

        $page = $updater->post('/public/migrate/');
        $report->check('the browser that ran the update, signed in with the old password, is refused by the migration page (POST)',
            $page->status === 403 && $page->contains('Access Denied'), $page->status . ' ' . $page->excerpt());
        $report->check('and nothing runs then either',
            (int) $site->value('SELECT COUNT(*) FROM lstr_migrations WHERE migration_number = ?', [126]) === 0);
        $report->check('and the admin pages send it to sign in', !self::admitted($updater));
    }

    /** A new browser, signed in. */
    private static function signedIn(LusterSite $site): Browser
    {
        $browser = new Browser($site->url);
        $browser->get('/public/admin/login');
        $page = $browser->post('/public/admin/login', [
            'username' => LusterSite::ADMIN_USER,
            'password' => LusterSite::ADMIN_PASSWORD,
        ]);
        if ($page->status !== 200 || str_contains($page->url, '/login')) {
            throw new RuntimeException('Signing in a second browser failed. ' . $page->excerpt(600));
        }

        return $browser;
    }

    /** Whether the Dashboard opens, not the sign-in page. */
    private static function admitted(Browser $browser): bool
    {
        $page = $browser->get('/public/admin/');

        return $page->status === 200 && !str_contains($page->url, '/login');
    }
}
