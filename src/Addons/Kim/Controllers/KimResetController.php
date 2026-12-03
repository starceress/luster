<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Public controller for KIM password resets. A two-step flow: the fan enters
 their email to receive a time-limited reset link (1 hour TTL), then follows
 the link to set a new password. The response is always the same regardless
 of whether the email exists, to prevent account enumeration.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim\Controllers;

use Luster\Addons\Kim\KimMemberRepo;
use Luster\Addons\Kim\KimPasswordResetRepo;
use Luster\Core\Application;
use Luster\Core\Mailer;
use Luster\Core\PasswordPolicy;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Validator;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\CollectiveSuccessMessage;
use Luster\Support\FormGuard;

/**
 * KIM password reset flow.
 *
 * POST /kim/reset          — sends reset email, redirects to host page (no enumeration)
 * POST /kim/reset/confirm  — applies new password, consumes token, redirects to host page
 *
 * Never while the KIM add-on is switched off: public/embed/kim-reset.php calls
 * these methods itself, not through the routes, so both check (see switchedOff()).
 */
final class KimResetController
{
    private const TOKEN_TTL_SECONDS = 3600; // 1 hour
    private const SWITCHED_OFF      = 'The KIM list is not taking password resets.';

    public function __construct(private readonly Application $app) {}

    /**
     * True while Disable on the Add-ons page has KIM switched off. The routes are gone
     * then, but the reset snippet calls this controller directly, so each submit
     * checks too: no link goes out, no password changes and no link is used up.
     */
    private function switchedOff(): bool
    {
        return !$this->app->isAddonInstalled('Kim');
    }

    /**
     * The Collective Success Message's words for a reset moment. A link request says the
     * same whether the address was found, unknown, rate-limited or trapped, so nobody can
     * tell which.
     */
    private function collectiveMessage(string $action): string
    {
        return (new CollectiveSuccessMessage(new SiteSettingsRepo($this->app->getDatabase())))->render($action);
    }

    // -----------------------------------------------------------------------
    // POST /kim/reset
    // -----------------------------------------------------------------------

    /**
     * Processes the email-entry step. Issues time-limited reset tokens for each
     * approved KIM entry found for the submitted email, then sends a single email
     * containing all reset links. Always redirects with the same neutral flash
     * message to prevent account enumeration.
     */
    public function submit(Request $request, array $params): Response
    {
        if ($this->switchedOff()) {
            return Response::notFound(self::SWITCHED_OFF);
        }

        $baseUrl       = $this->app->getBaseUrl();
        $session       = $this->app->getSession();
        $rateLimit     = $this->app->getRateLimit();
        $ip            = $request->ip();
        $embedReturnTo = (string) $session->get('lstr_embed_return_to', '');
        $siteUrl       = (string) $this->app->getConfig()->get('site_url', '');
        $siteUrlOrBase = $siteUrl !== '' ? $siteUrl : $baseUrl;
        $fallbackUrl   = \Luster\Addons\Kim\KimPageLink::address(
            (new SiteSettingsRepo($this->app->getDatabase()))->get('kim_url_reset') ?: 'kim-reset.php',
            $siteUrlOrBase,
        );

        // Never reveal blocked status
        if ($rateLimit->isBlocked($ip, 'kim_reset')) {
            $session->remove('lstr_embed_return_to');
            $session->set('lstr_flash_success_html:kim_reset', $this->collectiveMessage('kim-reset-sent'));
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Honeypot — silent reject; same neutral message so bots see no difference
        $guard = new FormGuard($this->app->getDatabase());
        if ($guard->isTrapped($request)) {
            $session->remove('lstr_embed_return_to');
            $session->set('lstr_flash_success_html:kim_reset', $this->collectiveMessage('kim-reset-sent'));
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $email = trim((string) $request->post('email', ''));

        $v = new Validator(['email' => $email]);
        $v->field('email')->required()->email()->maxLength(255);

        $rateLimit->hit($ip, 'kim_reset', 5, 3600);

        if (!$v->fails()) {
            $db        = $this->app->getDatabase();
            $config    = $this->app->getConfig();
            $kimRepo   = new KimMemberRepo($db);
            $resetRepo = new KimPasswordResetRepo($db);
            $members   = $kimRepo->findAllByEmail($email);
            $siteName  = (string) $config->get('site_name', '');

            $listingRepo = new \Luster\Repositories\ListingRepo($db, $config);
            $siteUrl     = (string) $config->get('site_url', '');

            // A saved Password Reset page wins, the same as the sign-up email. With
            // none saved, the link goes back to the page the fan asked from. Either
            // way it has to be a full address, because it's going in an email.
            $hasSavedPage = trim((string) (new SiteSettingsRepo($db))->get('kim_url_reset')) !== '';
            $returnPage   = \Luster\Support\ReturnPageAddress::forEmail($embedReturnTo, $siteUrlOrBase);
            $kimResetPage = $hasSavedPage || $returnPage === '' ? $fallbackUrl : $returnPage;

            $resetLinks  = [];
            $recipientName = '';

            foreach ($members as $member) {
                if ($member->pending) {
                    continue;
                }

                $rawToken = $resetRepo->issueLocked($member->id, $email, self::TOKEN_TTL_SECONDS);
                if ($rawToken === null) {
                    continue;
                }

                $resetUrl = \Luster\Support\ResetLink::withToken($kimResetPage, $rawToken);

                $listing     = $listingRepo->getById($member->fanlistingId);
                $listingName = $listing !== null ? ($listing->subject ?: $listing->title) : 'Listing #' . $member->fanlistingId;

                $resetLinks[] = ['listing' => $listingName, 'url' => $resetUrl];
                if ($recipientName === '') {
                    $recipientName = $member->name;
                }
            }

            if ($resetLinks !== []) {
                try {
                    $ownerName  = (string) $config->get('owner_name',  '');
                    $ownerEmail = (string) $config->get('owner_email', '');

                    // Single entry: bare reset URL. Multiple entries: numbered list.
                    if (count($resetLinks) === 1) {
                        $resetUrlText = $resetLinks[0]['url'];
                    } else {
                        $lines = [];
                        foreach ($resetLinks as $i => $link) {
                            $lines[] = ($i + 1) . '. ' . $link['listing'] . "\n   " . $link['url'];
                        }
                        $resetUrlText = implode("\n\n", $lines);
                    }

                    $emailRepo = new EmailTemplateRepo($this->app->getDatabase());
                    $tokens    = EmailTemplateRepo::buildKimTokens(
                        listingName:  $siteName,
                        listingUrl:   (string) $this->app->getConfig()->get('site_url', ''),
                        siteName:     $siteName,
                        ownerName:    $ownerName,
                        ownerEmail:   $ownerEmail,
                        kimName:      $recipientName,
                        kimEmail:     $email,
                        resetUrl:     $resetUrlText,
                        kimUpdateUrl: \Luster\Addons\Kim\KimPageLink::address(
                            (new \Luster\Repositories\SiteSettingsRepo($this->app->getDatabase()))->get('kim_url_update') ?: 'kim-update.php',
                            ((string) $this->app->getConfig()->get('site_url', '')) ?: (string) $this->app->getConfig()->get('app_url', ''),
                        ),
                    );
                    [$subject, $body] = $emailRepo->resolveForListing(null, EmailTemplateRepo::TYPE_KIM_RESET, $tokens);

                    if ($subject !== '') {
                        $mailer = new Mailer($config);
                        $mailer->send($email, $recipientName, $subject, $body);
                    }
                } catch (\Throwable $e) {
                    error_log('[KIM] Password reset email failed: ' . $e->getMessage());
                }
            }
        }

        // Always flash the same neutral message — never enumerate
        $session->remove('lstr_embed_return_to');
        $session->set('lstr_flash_success_html:kim_reset', $this->collectiveMessage('kim-reset-sent'));
        return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
    }

    // -----------------------------------------------------------------------
    // POST /kim/reset/confirm
    // -----------------------------------------------------------------------

    /**
     * Validates the token and new password, then applies the password change
     * and consumes the reset token so it cannot be reused.
     */
    public function submitConfirm(Request $request, array $params): Response
    {
        if ($this->switchedOff()) {
            return Response::notFound(self::SWITCHED_OFF);
        }

        $baseUrl       = $this->app->getBaseUrl();
        $session       = $this->app->getSession();
        $rateLimit     = $this->app->getRateLimit();
        $ip            = $request->ip();
        $embedReturnTo = (string) $session->get('lstr_embed_return_to', '');

        $siteUrl       = (string) $this->app->getConfig()->get('site_url', '');
        $siteUrlOrBase = $siteUrl !== '' ? $siteUrl : $baseUrl;
        $resetPageUrl  = \Luster\Addons\Kim\KimPageLink::address(
            (new SiteSettingsRepo($this->app->getDatabase()))->get('kim_url_reset') ?: 'kim-reset.php',
            $siteUrlOrBase,
        );
        $fallbackUrl   = $embedReturnTo !== '' ? $embedReturnTo : $resetPageUrl;

        $rawToken = trim((string) $request->post('token', ''));

        $confirmReturnUrl = $fallbackUrl;
        if ($rawToken !== '') {
            $confirmReturnUrl = \Luster\Support\ResetLink::withToken($confirmReturnUrl, $rawToken);
        }

        if ($rateLimit->isBlocked($ip, 'kim_reset')) {
            $session->set('lstr_flash_error:kim_reset', 'Too many attempts. Please try again later.');
            return Response::redirect($confirmReturnUrl);
        }

        if ($rawToken === '') {
            $session->set('lstr_flash_error:kim_reset', 'Missing token. Please use the link from your email.');
            return Response::redirect($fallbackUrl);
        }

        $resetRepo = new KimPasswordResetRepo($this->app->getDatabase());
        $tokenRow  = $resetRepo->findValidByToken(hash('sha256', $rawToken));

        if ($tokenRow === null) {
            $rateLimit->hit($ip, 'kim_reset', 5, 3600);
            $session->set('lstr_flash_error:kim_reset', 'This reset link has expired or is invalid. Please request a new one.');
            return Response::redirect($fallbackUrl);
        }

        $newPassword        = (string) $request->post('new_password',         '');
        $newPasswordConfirm = (string) $request->post('new_password_confirm', '');

        $v = new Validator(['new_password' => $newPassword]);
        PasswordPolicy::apply($v->field('new_password'));

        if ($v->fails()) {
            $session->set('lstr_flash_error:kim_reset', implode(' ', $v->allErrors()));
            return Response::redirect($confirmReturnUrl);
        }

        if ($newPassword !== $newPasswordConfirm) {
            $session->set('lstr_flash_error:kim_reset', 'Passwords do not match. Please try again.');
            return Response::redirect($confirmReturnUrl);
        }

        $kimMemberId = (int) $tokenRow['kim_member_id'];
        $kimRepo     = new KimMemberRepo($this->app->getDatabase());
        $db          = $this->app->getDatabase();
        $newHash     = password_hash($newPassword, PASSWORD_ARGON2ID);

        // The entry is locked first, the same order moving it uses, so either this link is
        // used before the move or the move has already revoked it. A failed write rolls
        // the token back, so the link still works.
        $db->beginTransaction();
        try {
            $entry = $kimRepo->lockById($kimMemberId);

            // Atomically claim the token right before applying the password
            // change - closes the race where two concurrent requests with the
            // same raw token both pass the findValidByToken() check above before
            // either has consumed it.
            $claimed = $entry !== null ? $resetRepo->verifyAndConsume(hash('sha256', $rawToken)) : null;
            if ($claimed === null || (int) $claimed['kim_member_id'] !== $kimMemberId) {
                $db->rollBack();
                $session->set('lstr_flash_error:kim_reset', 'This reset link has expired or is invalid. Please request a new one.');
                return Response::redirect($fallbackUrl);
            }

            $kimRepo->update($kimMemberId, ['password' => $newHash]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->pdo()->inTransaction()) {
                $db->rollBack();
            }
            error_log('[KIM] Applying a password reset failed: ' . $e->getMessage());
            $session->set('lstr_flash_error:kim_reset', "Couldn't save your new password because of a database error. Your link still works, so please try again.");
            return Response::redirect($confirmReturnUrl);
        }

        $rateLimit->clear($ip, 'kim_reset');

        $session->remove('lstr_embed_return_to');
        $session->set('lstr_flash_success_html:kim_reset', $this->collectiveMessage('kim-reset-done'));
        return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
    }

}
