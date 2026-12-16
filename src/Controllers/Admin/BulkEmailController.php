<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Sends bulk announcements to approved members of one or all listings. The preview
 shows a real member's finished email and keeps a one-time key for the send; the
 send checks nothing changed since, uses the key up for good, then sends each
 recipient their own copy. Also manages saved email templates (create, update,
 delete) that can be loaded into the compose form.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\Mailer;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\UrlGuard;
use Luster\Core\Validator;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\SavedEmailRepo;
use Luster\Support\BulkEmailAudience;

/**
 * Handles bulk announcement emails and the saved email template library
 * (docs/PLAN_bulk-email-preview-2026-12-15.md).
 *
 * Preview and Send on the composer both come to preview(), the one confirm step (Star, S1).
 * Its Send posts a key kept in the session with a fingerprint of every recipient's finished
 * email; send() refuses a missing or used key, and a fingerprint that changed (S3), before
 * anything goes out. Every way back to the composer keeps the draft.
 */
final class BulkEmailController extends AdminController
{
    /** Where the open previews are kept: send key => time, listing and fingerprint. */
    private const PREVIEWS = 'lstr_bulk_previews';

    /** How many previews are kept at once (the oldest goes first). */
    private const KEPT_PREVIEWS = 10;

    /** How long a preview can be sent from, in seconds. */
    private const PREVIEW_LIFETIME = 3600;

    /**
     * @param \Closure|null $deliver Sends one email: fn(string $to, string $name, string $subject,
     *                               string $body): void, throwing when it fails. Mailer when null.
     */
    public function __construct(Application $app, private readonly ?\Closure $deliver = null)
    {
        parent::__construct($app);
    }

    // -----------------------------------------------------------------------
    // POST /admin/emails/preview
    // -----------------------------------------------------------------------

    /**
     * The confirm page: a real member's finished email, the audience, anything typed like a
     * token Luster doesn't fill, and Send (with a fresh one-time key) or Edit Message.
     */
    public function preview(Request $request, array $params): Response
    {
        [$listingId, $subject, $body] = $this->draft($request);

        if ($listingId === null) {
            return $this->backToComposer('Choose who to send it to.', $listingId, $subject, $body);
        }
        $v = new Validator(['subject' => $subject, 'body' => $body]);
        $v->field('subject')->required()->maxLength(255);
        $v->field('body')->required()->maxLength(50000);
        if ($v->fails()) {
            return $this->backToComposer(implode(' ', $v->allErrors()), $listingId, $subject, $body);
        }

        return $this->previewPage($listingId, $subject, $body, '');
    }

    // -----------------------------------------------------------------------
    // POST /admin/emails/send
    // -----------------------------------------------------------------------

    /**
     * Sends the previewed email, one copy per recipient. In this order, with the session open
     * until the last step: the key must be this session's and under an hour old; the
     * recipients and their finished emails must match the preview (S3), or the preview comes
     * back with a new key; only then is the key removed and the session written out, so a
     * request killed halfway can't leave the key for a repeat, and the emails go.
     */
    public function send(Request $request, array $params): Response
    {
        [$listingId, $subject, $body] = $this->draft($request);
        if ($listingId === null || $subject === '' || $body === '') {
            return $this->backToComposer('Choose who to send it to, and write a subject and a message.', $listingId, $subject, $body);
        }

        $session  = $this->app->getSession();
        $key      = (string) $request->post('send_key', '');
        $previews = $this->previews();
        $record   = $previews[$key] ?? null;
        if ($key === '' || $record === null || (int) $record['listing'] !== $listingId) {
            return $this->backToComposer('This email was already sent or its preview is out of date. Nothing was sent.', $listingId, $subject, $body);
        }

        $audience = BulkEmailAudience::for($this->app);
        $found    = $audience->collect($listingId);
        if ($found['missing']) {
            return $this->backToComposer('The listing this email was for has been deleted. Nothing was sent. Choose who to send it to.', null, $subject, $body);
        }
        $recipients = $found['recipients'];
        if (count($recipients) > BulkEmailAudience::MAX_RECIPIENTS) {
            return $this->backToComposer(self::overLimit(count($recipients)), $listingId, $subject, $body);
        }

        if (!hash_equals((string) $record['fingerprint'], $audience->fingerprint($recipients, $subject, $body))) {
            unset($previews[$key]);
            $session->set(self::PREVIEWS, $previews);
            $n = count($recipients);

            return $this->previewPage($listingId, $subject, $body,
                'The recipients or their details changed since your preview (now ' . $n . ' recipient' . ($n === 1 ? '' : 's') . '). Check them, then send.');
        }

        // Used up for good before anything goes out.
        unset($previews[$key]);
        $session->set(self::PREVIEWS, $previews);
        $adminId = (int) $session->get('lstr_admin_id');
        $session->save();

        $config  = $this->app->getConfig();
        $mailer  = null;
        $deliver = $this->deliver ?? static function (string $to, string $name, string $finishedSubject, string $finishedBody) use ($config, &$mailer): void {
            $mailer ??= new Mailer($config);
            $mailer->send($to, $name, $finishedSubject, $finishedBody);
        };
        set_time_limit(300);

        $sent   = 0;
        $failed = [];
        foreach ($recipients as $recipient) {
            try {
                $deliver($recipient['email'], $recipient['name'], $audience->subjectFor($recipient, $subject), $audience->personalize($body, $recipient));
                $sent++;
            } catch (\Throwable $e) {
                $failed[] = $recipient['email'];
                error_log('[Luster] Bulk email failed for ' . $recipient['email'] . ': ' . $e->getMessage());
            }
        }

        $scope = $listingId === 0 ? 'all listings' : "listing #{$listingId} ({$found['label']})";
        (new ActivityRepo($this->app->getDatabase()))->log(
            $adminId,
            'bulk_email.send',
            "Sent bulk email to {$sent} member(s) across {$scope}. Subject: {$subject}",
            $request->ip(),
        );

        return $this->adminLayout('admin/emails/result.php', 'Emails', 'emails', [
            'listing_title' => $found['label'],
            'listing_id'    => $listingId,
            'subject'       => $subject,
            'body'          => $body,
            'sent'          => $sent,
            'total'         => count($recipients),
            'failed'        => $failed,
        ], '', [
            $this->crumb('Emails', $this->adminUrl('/admin/emails')),
            $this->crumb('Bulk Email'),
        ]);
    }

    // -----------------------------------------------------------------------
    // POST /admin/emails/edit
    // -----------------------------------------------------------------------

    /** Back to the composer with the listing, subject and message as they were. */
    public function edit(Request $request, array $params): Response
    {
        [$listingId, $subject, $body] = $this->draft($request);

        return $this->backToComposer('', $listingId, $subject, $body);
    }

    // -----------------------------------------------------------------------
    // GET /admin/new-email-template — redirect to unified page
    // -----------------------------------------------------------------------

    /**
     * Redirects the legacy /admin/new-email-template URL to the Custom Templates tab
     * on the unified Emails page.
     */
    public function savedEmailsRedirect(Request $request, array $params): Response
    {
        return Response::redirect($this->app->getBaseUrl() . '/admin/emails?tab=custom');
    }

    // -----------------------------------------------------------------------
    // POST /admin/new-email-template/save
    // -----------------------------------------------------------------------

    /**
     * Creates a new saved email template from the compose form.
     *
     * Validates that name and body are non-empty. If the POST includes aff_ids
     * (selected-affiliate context), those IDs are stashed in the session so the
     * compose form reloads correctly after save. The referer header is honoured
     * for the redirect when it is a same-origin URL.
     */
    public function saveTemplate(Request $request, array $params): Response
    {
        $name    = trim((string) $request->post('tpl_name', ''));
        $subject = trim((string) $request->post('tpl_subject', ''));
        $body    = trim((string) $request->post('tpl_body', ''));

        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $referer = trim((string) $request->post('referer', ''));
        $redirect = ($referer !== '' && UrlGuard::isSameOriginUrl($referer, $baseUrl))
            ? $referer
            : $baseUrl . '/admin/emails?tab=custom';

        // Restore selected-recipient context so selected-mode composers reload correctly
        $affIds = array_values(array_filter(
            array_map('intval', (array) $request->post('aff_ids', [])),
            fn(int $id) => $id > 0
        ));
        if (!empty($affIds)) {
            $session->set('lstr_aff_selected_ids', $affIds);
        }

        if ($name === '' || $body === '') {
            $session->set('lstr_flash_error', 'Template name and body are required.');
            return Response::redirect($redirect);
        }

        (new SavedEmailRepo($this->app->getDatabase()))->create($name, $subject, $body);

        $session->set('lstr_flash_success', 'Template "' . $name . '" saved.');
        return Response::redirect($redirect);
    }

    // -----------------------------------------------------------------------
    // POST /admin/new-email-template/{id}/update
    // -----------------------------------------------------------------------

    /**
     * Updates an existing saved email template's name, subject, and body.
     *
     * Returns a flash error if the template does not exist or the required
     * fields (name, body) are blank.
     */
    public function updateTemplate(Request $request, array $params): Response
    {
        $id      = (int) ($params['id'] ?? 0);
        $name    = trim((string) $request->post('tpl_name', ''));
        $subject = trim((string) $request->post('tpl_subject', ''));
        $body    = trim((string) $request->post('tpl_body', ''));

        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($name === '' || $body === '') {
            $session->set('lstr_flash_error', 'Template name and body are required.');
            return Response::redirect($baseUrl . '/admin/emails?tab=custom');
        }

        $repo = new SavedEmailRepo($this->app->getDatabase());
        if ($repo->getById($id) === null) {
            $session->set('lstr_flash_error', 'Template not found.');
            return Response::redirect($baseUrl . '/admin/emails?tab=custom');
        }

        $repo->update($id, $name, $subject, $body);

        $session->set('lstr_flash_success', 'Template "' . $name . '" updated.');
        return Response::redirect($baseUrl . '/admin/emails?tab=custom');
    }

    // -----------------------------------------------------------------------
    // POST /admin/new-email-template/{id}/delete
    // -----------------------------------------------------------------------

    /**
     * Deletes a saved email template. The delete is unconditional — no confirmation
     * page is shown; the admin's POST is treated as the confirmation.
     */
    public function deleteTemplate(Request $request, array $params): Response
    {
        $id      = (int) ($params['id'] ?? 0);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        (new SavedEmailRepo($this->app->getDatabase()))->delete($id);

        $session->set('lstr_flash_success', 'Template deleted.');
        return Response::redirect($baseUrl . '/admin/emails?tab=custom');
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * The listing, subject and message a form sent. The listing is null when it's not a number
     * (the composer's "Choose who to send to"): never read as All Listings.
     *
     * @return array{0: ?int, 1: string, 2: string}
     */
    private function draft(Request $request): array
    {
        $listing = $request->post('listing_id', '');
        $listing = is_string($listing) && ctype_digit($listing) ? (int) $listing : null;
        $subject = $request->post('subject', '');
        $body    = $request->post('body', '');

        return [$listing, is_string($subject) ? trim($subject) : '', is_string($body) ? trim($body) : ''];
    }

    /**
     * Back to the composer with the draft kept in the session (never in a URL), and $message
     * as an error when there is one. A listing that's null, or no longer exists, comes back as
     * "Choose who to send to", never as All Listings.
     */
    private function backToComposer(string $message, ?int $listingId, string $subject, string $body): Response
    {
        $session = $this->app->getSession();
        if ($message !== '') {
            $session->set('lstr_flash_error', $message);
        }
        $session->set('lstr_flash_old', [
            'listing_id'      => $listingId ?? 0,
            'listing_missing' => $listingId === null,
            'subject'         => $subject,
            'body'            => $body,
        ]);

        return Response::redirect($this->app->getBaseUrl() . '/admin/emails?tab=bulk');
    }

    /** The preview page, with a new key kept for its Send when there's anyone to send to. */
    private function previewPage(int $listingId, string $subject, string $body, string $notice): Response
    {
        $audience = BulkEmailAudience::for($this->app);
        $found    = $audience->collect($listingId);
        if ($found['missing']) {
            return $this->backToComposer('The listing this email was for has been deleted. Choose who to send it to.', null, $subject, $body);
        }
        $recipients = $found['recipients'];
        $total      = count($recipients);
        $overLimit  = $total > BulkEmailAudience::MAX_RECIPIENTS;

        $example = null;
        $first   = $recipients !== [] ? reset($recipients) : null;
        if ($first !== null) {
            $example = [
                'name'    => $first['name'],
                'email'   => $first['email'],
                'listing' => $first['listing_subject'] !== '' ? $first['listing_subject'] : $first['listing_title'],
                'subject' => $audience->subjectFor($first, $subject),
                'body'    => $audience->personalize($body, $first),
            ];
        }

        $sendKey = '';
        if ($total > 0 && !$overLimit) {
            $sendKey  = bin2hex(random_bytes(16));
            $previews = $this->previews();
            $previews[$sendKey] = [
                'time'        => time(),
                'listing'     => $listingId,
                'fingerprint' => $audience->fingerprint($recipients, $subject, $body),
            ];
            // The newest ones only.
            $this->app->getSession()->set(self::PREVIEWS, array_slice($previews, -self::KEPT_PREVIEWS, null, true));
        }

        return $this->adminLayout('admin/emails/preview.php', 'Emails', 'emails', [
            'listing_id'     => $listingId,
            'listing_title'  => $listingId === 0 ? 'All Listings' : $found['label'],
            'subject'        => $subject,
            'body'           => $body,
            'total'          => $total,
            'sample'         => array_slice(array_column($recipients, 'email'), 0, 5),
            'example'        => $example,
            'unknown_tokens' => BulkEmailAudience::unknownTokens($subject, $body),
            'over_limit'     => $overLimit,
            'over_limit_message' => $overLimit ? self::overLimit($total) : '',
            'send_key'       => $sendKey,
            'notice'         => $notice,
        ], '', [
            $this->crumb('Emails', $this->adminUrl('/admin/emails')),
            $this->crumb('Bulk Email'),
        ]);
    }

    /**
     * The open previews this session can still send from, under an hour old.
     *
     * @return array<string, array{time: int, listing: int, fingerprint: string}>
     */
    private function previews(): array
    {
        $kept = $this->app->getSession()->get(self::PREVIEWS, []);
        if (!is_array($kept)) {
            return [];
        }

        return array_filter($kept, static fn (mixed $p): bool => is_array($p)
            && is_int($p['time'] ?? null) && $p['time'] >= time() - self::PREVIEW_LIFETIME
            && is_int($p['listing'] ?? null) && is_string($p['fingerprint'] ?? null));
    }

    private static function overLimit(int $total): string
    {
        return sprintf(
            'This audience has %d recipients, which is over the %d-recipient limit for a single send. '
            . 'Narrow the audience (pick a single listing instead of All Listings) and try again.',
            $total,
            BulkEmailAudience::MAX_RECIPIENTS,
        );
    }
}
