<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Repositories\EmailTemplateRepo;

/** The "stop emailing passwords" reminder and its undo, through the real pages. */
final class EmailChangesCheck
{
    private const OLD_BODY = "Hello {fan_name}\n\nPassword: {fan_password}\n\nBye";

    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('The password reminder, its suggested rewrite and undo');

        self::switchAndUndo($report, $site);
        self::offSwitchesSpelledDifferently($report, $site);
        self::realLeftoversCanGo($report, $site);

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    private static function switchAndUndo(Report $report, LusterSite $site): void
    {
        $site->browser->get('/public/admin/emails?tab=templates');
        $site->browser->post('/public/admin/email-templates/save', [
            'scope'              => 'global',
            'email_subject_join' => 'Welcome',
            'email_body_join'    => self::OLD_BODY,
            'email_enabled_join' => '1',
        ]);

        $emails = $site->browser->get('/public/admin/emails?tab=templates');
        $report->check('the reminder appears for a saved email with a password', $emails->contains('password-emails'), $emails->excerpt());

        $review      = $site->browser->get('/public/admin/email-templates/password-switch?listing_id=0&type=join');
        $fingerprint = $review->hiddenValue('fingerprint');
        if (!$report->check('the suggested rewrite opens', $fingerprint !== '', $review->excerpt())) {
            return;
        }

        $site->browser->post('/public/admin/email-templates/password-switch', [
            'listing_id' => '0', 'type' => 'join', 'fingerprint' => $fingerprint,
        ]);

        $body = (string) $site->value("SELECT body FROM lstr_email_templates WHERE fanlisting_id = 0 AND type = 'join'");
        $report->check('confirming it takes the password out', !str_contains($body, '{fan_password}'), $body);

        $revision = (int) $site->value('SELECT id FROM lstr_email_template_revisions ORDER BY id DESC LIMIT 1');
        $report->check('it keeps what it replaced', $revision > 0);

        $site->browser->get('/public/admin/emails?tab=templates');
        $site->browser->post('/public/admin/email-templates/password-undo', ['revision_id' => (string) $revision]);

        $body = (string) $site->value("SELECT body FROM lstr_email_templates WHERE fanlisting_id = 0 AND type = 'join'");
        $report->check('undo puts it back exactly', str_replace("\r\n", "\n", $body) === self::OLD_BODY, $body);

        $site->pdo()->exec("DELETE FROM lstr_email_templates WHERE fanlisting_id = 0 AND type = 'join'");
    }

    /**
     * The column ignores capitals, accents and trailing spaces, so each of these IS the
     * Join email to the code that sends it. Turned off, it's what stops Join emails
     * going out, so it must never be offered up as a leftover to delete.
     */
    private static function offSwitchesSpelledDifferently(Report $report, LusterSite $site): void
    {
        $repo = new EmailTemplateRepo($site->luster());

        foreach (['Join' => 'capitals', "jo\u{00ED}n" => 'an accent', 'join ' => 'a trailing space'] as $stored => $how) {
            $site->pdo()->prepare("INSERT INTO lstr_email_templates (fanlisting_id, type, enabled, subject, body) VALUES (0, :type, 0, 'Hi', 'Password: {fan_password}')")
                ->execute(['type' => $stored]);

            $found = $repo->getGlobal('join');
            $report->check("a row spelled with {$how} is what the sender finds, and it's off", $found !== null && !$found->enabled);

            $emails = $site->browser->get('/public/admin/emails?tab=templates');
            $report->check("the Emails page doesn't offer to remove it ({$how})", !$emails->contains('password-remove-stale'), $emails->excerpt());

            $fingerprint = \Luster\Support\EmailTemplateChanges::fingerprint((new \Luster\Support\EmailTemplateChanges($site->luster()))->read(0, $stored));
            $site->browser->post('/public/admin/email-templates/password-remove-stale', [
                'listing_id' => '0', 'type' => $stored, 'fingerprint' => $fingerprint,
            ]);

            $found = (new EmailTemplateRepo($site->luster()))->getGlobal('join');
            $report->check("forcing the remove is refused, and Join emails stay off ({$how})", $found !== null && !$found->enabled);

            $site->pdo()->exec('DELETE FROM lstr_email_templates WHERE fanlisting_id = 0 AND type = ' . $site->pdo()->quote($stored));
        }
    }

    private static function realLeftoversCanGo(Report $report, LusterSite $site): void
    {
        $site->pdo()->exec("INSERT INTO lstr_email_templates (fanlisting_id, type, enabled, subject, body) VALUES (0, 'an_old_leftover', 1, 'Hi', 'Password: {fan_password}')");

        $emails = $site->browser->get('/public/admin/emails?tab=templates');
        $report->check('a real leftover is offered for removal', $emails->contains('password-remove-stale'), $emails->excerpt());

        $fingerprint = \Luster\Support\EmailTemplateChanges::fingerprint((new \Luster\Support\EmailTemplateChanges($site->luster()))->read(0, 'an_old_leftover'));
        $site->browser->post('/public/admin/email-templates/password-remove-stale', [
            'listing_id' => '0', 'type' => 'an_old_leftover', 'fingerprint' => $fingerprint,
        ]);

        $left = (int) $site->value("SELECT COUNT(*) FROM lstr_email_templates WHERE type = 'an_old_leftover'");
        $report->check('and removing it works', $left === 0);
    }
}
