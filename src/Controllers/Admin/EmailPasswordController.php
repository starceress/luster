<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The actions behind the "emails that use a password token" reminder: reviewing a
 suggested replacement and confirming it, removing a copy nothing reads, and
 undoing either one.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\EmailPasswordReminder;
use Luster\Support\EmailPasswordRewrite;
use Luster\Support\EmailTemplateChanges;

/**
 * Nothing here changes an email unless the owner asked for that exact change. Each
 * POST checks again what the email is, from a fresh read that raises its errors, and
 * carries the fingerprint of what the owner was looking at.
 */
final class EmailPasswordController extends AdminController
{
    private const CHANGED_MESSAGE = "That email has changed since you looked at it, so nothing was saved. Please check it and try again.";
    private const FAILED_MESSAGE  = "Luster couldn't save that, so nothing changed. Please try again.";

    /** GET /admin/email-templates/password-switch: the owner's words next to the suggested ones. */
    public function review(Request $request, array $params): Response
    {
        $listingId = (int) $request->query('listing_id', '0');
        $type      = (string) $request->query('type', '');

        try {
            $reminder = EmailPasswordReminder::for($this->app);
            $names    = $reminder->listingNames();
            $type     = $reminder->readerType($listingId, $type);
            $row      = $this->changes()->read($listingId, $type);
        } catch (\Throwable $e) {
            error_log('[Luster] Reviewing an email password switch failed: ' . $e->getMessage());
            return $this->backWith('lstr_flash_error', "Luster couldn't read that email. Please try again.");
        }

        if ($row === null || EmailPasswordReminder::kindOf($listingId, $type, $row->subject . $row->body, $names) !== EmailPasswordReminder::SENDS_PASSWORD) {
            return $this->backWith('lstr_flash_error', "That email doesn't send a password anymore.");
        }

        $suggestion = EmailPasswordRewrite::suggest($type, $row->subject, $row->body);

        return $this->adminLayout('admin/emails/password-switch.php', 'Emails', 'email-templates', [
            'listing_id'  => $listingId,
            'type'        => $type,
            'email_label' => $type === EmailTemplateRepo::TYPE_KIM_SIGNUP ? 'KIM Sign-Up Confirmation' : 'Join Confirmation',
            'where'       => EmailPasswordReminder::where($listingId, $names),
            'row'         => $row,
            'suggestion'  => $suggestion,
            'fingerprint' => EmailTemplateChanges::fingerprint($row),
            'edit_url'    => $this->editUrl($listingId, $type),
        ], '', [
            $this->crumb('Emails', $this->adminUrl('/admin/emails?tab=templates')),
            $this->crumb('Stop sending a password'),
        ]);
    }

    /** POST /admin/email-templates/password-switch: the owner confirmed the suggestion. */
    public function apply(Request $request, array $params): Response
    {
        $listingId = (int) $request->post('listing_id', '0');
        $type      = (string) $request->post('type', '');
        $expected  = (string) $request->post('fingerprint', '');

        try {
            $reminder = EmailPasswordReminder::for($this->app);
            $names    = $reminder->listingNames();
            $type     = $reminder->readerType($listingId, $type);
            $row      = $this->changes()->read($listingId, $type);

            if (EmailTemplateChanges::fingerprint($row) !== $expected) {
                return $this->backWith('lstr_flash_error', self::CHANGED_MESSAGE);
            }
            if ($row === null || EmailPasswordReminder::kindOf($listingId, $type, $row->subject . $row->body, $names) !== EmailPasswordReminder::SENDS_PASSWORD) {
                return $this->backWith('lstr_flash_error', "That email doesn't send a password anymore.");
            }

            $suggestion = EmailPasswordRewrite::suggest($type, $row->subject, $row->body);
            $outcome    = $this->changes()->replace($listingId, $type, $expected, $suggestion['subject'], $suggestion['body']);
        } catch (\Throwable $e) {
            error_log('[Luster] Switching an email away from a password failed: ' . $e->getMessage());
            return $this->backWith('lstr_flash_error', self::FAILED_MESSAGE);
        }

        if ($outcome !== EmailTemplateChanges::DONE) {
            return $this->backWith('lstr_flash_error', self::CHANGED_MESSAGE);
        }

        $this->log($request, 'email_templates.password_switch', "Stopped the {$type} email sending a password (" . EmailPasswordReminder::where($listingId, $names) . ')');

        return $this->backWith('lstr_flash_success', "That email doesn't send a password anymore. Changed your mind? You can undo it on this page.");
    }

    /** POST /admin/email-templates/password-remove-stale */
    public function removeStale(Request $request, array $params): Response
    {
        $listingId = (int) $request->post('listing_id', '0');
        $type      = (string) $request->post('type', '');
        $expected  = (string) $request->post('fingerprint', '');

        try {
            $reminder = EmailPasswordReminder::for($this->app);
            $names    = $reminder->listingNames();
            $type     = $reminder->readerType($listingId, $type);
            $row      = $this->changes()->read($listingId, $type);

            if (EmailTemplateChanges::fingerprint($row) !== $expected) {
                return $this->backWith('lstr_flash_error', self::CHANGED_MESSAGE);
            }
            // Only a row nothing reads. This must never be a way to delete a working email.
            if ($row === null || EmailPasswordReminder::kindOf($listingId, $type, $row->subject . $row->body, $names) !== EmailPasswordReminder::STALE) {
                return $this->backWith('lstr_flash_error', "That copy can't be removed from here.");
            }

            $outcome = $this->changes()->remove($listingId, $type, $expected);
        } catch (\Throwable $e) {
            error_log('[Luster] Removing a stale email copy failed: ' . $e->getMessage());
            return $this->backWith('lstr_flash_error', self::FAILED_MESSAGE);
        }

        if ($outcome !== EmailTemplateChanges::DONE) {
            return $this->backWith('lstr_flash_error', self::CHANGED_MESSAGE);
        }

        $this->log($request, 'email_templates.password_remove_stale', "Removed a stale copy of the {$type} email");

        return $this->backWith('lstr_flash_success', 'Stale copy removed. Changed your mind? You can undo it on this page.');
    }

    /** POST /admin/email-templates/password-undo */
    public function undo(Request $request, array $params): Response
    {
        try {
            $outcome = $this->changes()->undo((int) $request->post('revision_id', '0'));
        } catch (\Throwable $e) {
            error_log('[Luster] Undoing an email template change failed: ' . $e->getMessage());
            return $this->backWith('lstr_flash_error', self::FAILED_MESSAGE);
        }

        return match ($outcome) {
            EmailTemplateChanges::DONE => $this->logged($request),
            EmailTemplateChanges::GONE => $this->backWith('lstr_flash_error', 'That change has already been undone.'),
            default                    => $this->backWith('lstr_flash_error', "That email has been edited since, so undoing this would lose your edits. Nothing was changed."),
        };
    }

    private function logged(Request $request): Response
    {
        $this->log($request, 'email_templates.password_undo', 'Undid a change to an email template');

        return $this->backWith('lstr_flash_success', 'Undone. That email is back the way it was.');
    }

    private function changes(): EmailTemplateChanges
    {
        return new EmailTemplateChanges($this->app->getDatabase());
    }

    private function log(Request $request, string $action, string $description): void
    {
        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id'),
            $action,
            $description,
            $request->ip(),
        );
    }

    private function backWith(string $flashKey, string $message): Response
    {
        $this->app->getSession()->set($flashKey, $message);

        return Response::redirect($this->app->getBaseUrl() . '/admin/emails?tab=templates#password-emails');
    }

    private function editUrl(int $listingId, string $type): string
    {
        return $this->adminUrl('/admin/emails?tab=templates&listing=' . self::scopeName($listingId) . '&type=' . urlencode($type));
    }

    /** What the Emails page's listing= filter calls this scope. */
    public static function scopeName(int $listingId): string
    {
        return match (true) {
            $listingId === 0                                => 'global',
            $listingId === EmailTemplateRepo::COLLECTIVE_ID => 'collective',
            default                                         => (string) $listingId,
        };
    }
}
