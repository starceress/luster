<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable KIM (Keep In Mind) List password reset form. Handles both steps
 of the reset flow inline: the initial email-entry form and the new-password
 confirmation form (triggered automatically when a ?token= query parameter is
 present). The form self-posts to the host page and redirects back after each
 step with flash messages.

 While the KIM add-on is switched off (Disable on the Add-ons page), this
 prints nothing, sends no reset links and changes no passwords. A link sent
 earlier still works once KIM is back on, until it runs out as usual.
*/

declare(strict_types=1);

use Luster\Addons\Kim\KimNav;
use Luster\Core\TemplateEngine;
use Luster\Core\View;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FormTemplateRenderer;

// ---------------------------------------------------------------------------
// 1. Bootstrap Luster
// ---------------------------------------------------------------------------

$_lusterRoot = dirname(__DIR__, 2);

if (!is_file($_lusterRoot . '/vendor/autoload.php') || !is_file($_lusterRoot . '/config/app.php')) {
    $_lusterHtml = '<p class="fl-errors">Luster embed error: Luster is not installed correctly.</p>';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

defined('LUSTER_BASE') || define('LUSTER_BASE', $_lusterRoot);

/** @var \Luster\Core\Application $_lusterApp */
$_lusterApp = require $_lusterRoot . '/bootstrap.php';

// Switched off: nothing on the page, a reset link opened now isn't even looked
// up, and a form sent from a tab opened earlier is never handed to the
// controller, so no link goes out and no password changes. Before the session
// starts, so a switched-off form doesn't start one either.
if (!$_lusterApp->isAddonInstalled('Kim')) {
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

$_lusterSessionError = View::startEmbedSession($_lusterApp->getSession());
if ($_lusterSessionError !== null) {
    if ($luster_return ?? false) {
        return $_lusterSessionError;
    }
    echo $_lusterSessionError;
    return;
}
// A member form gets FormGuard's hidden trap alone: a password or an emailed
// link already gates it, so it has no time check or question.
$_lusterGuardFields = (new \Luster\Support\FormGuard($_lusterApp->getDatabase()))->trapField();
$_lusterRedirectTo = (string) ($luster_redirect_url ?? '');
if ($_lusterRedirectTo === '') {
    // Relative, not scheme://host/path - deliberately never trusts the
    // client-supplied Host header. A relative Location: header and a
    // relative <form action> both resolve against whatever page the
    // browser is actually on, so this works identically for every
    // legitimate embed on any domain without needing to know/validate
    // the host at all.
    $_lusterRedirectTo = (string) ($_SERVER['REQUEST_URI'] ?? '/');
}
// Strip ?token= from the stored return-to URL so clicking a reset link doesn't
// store the token-bearing URL as the post-confirm redirect target.
$_lusterRedirectToClean = (string) preg_replace('/([?&])token=[^&]*&?/', '$1', $_lusterRedirectTo);
$_lusterRedirectToClean = rtrim($_lusterRedirectToClean, '?&');
$_lusterApp->getSession()->set('lstr_embed_return_to', $_lusterRedirectToClean);
$_lusterMarker = 'kim_reset';

// Determine step: confirm (token in GET) or email-entry
$_lusterKimResetStep = trim((string) ($_GET['token'] ?? '')) !== '' ? 'confirm' : 'request';

// ---------------------------------------------------------------------------
// POST handler — process form submissions inline (self-post)
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['_luster_embed_form'] ?? '') !== $_lusterMarker) {
        if ($luster_return ?? false) { return ''; }
        return;
    }
    if (!$_lusterApp->getCSRF()->validate((string) ($_POST['_csrf'] ?? ''))) {
        $_lusterApp->getSession()->set('lstr_flash_error:' . $_lusterMarker, 'Security check failed. Please reload the page and try again.');
        if (!headers_sent()) { header('Location: ' . $_lusterRedirectToClean, true, 302); exit; }
        echo '<script>window.location.replace(' . json_encode($_lusterRedirectToClean) . ');</script>';
        return;
    }
    if (($_POST['token'] ?? '') !== '') {
        $response = (new \Luster\Addons\Kim\Controllers\KimResetController($_lusterApp))
            ->submitConfirm(new \Luster\Core\Request(), []);
    } else {
        $response = (new \Luster\Addons\Kim\Controllers\KimResetController($_lusterApp))
            ->submit(new \Luster\Core\Request(), []);
    }
    $_lusterUrl = $response->getRedirectUrl() ?? $_lusterRedirectToClean;
    if (!headers_sent()) { header('Location: ' . $_lusterUrl, true, 302); exit; }
    echo '<script>window.location.replace(' . json_encode($_lusterUrl) . ');</script>';
    return;
}

// ---------------------------------------------------------------------------
// 2. Consume flash data
// ---------------------------------------------------------------------------

$_lusterSession  = $_lusterApp->getSession();
$_lusterSuccess  = (string) $_lusterSession->get('lstr_flash_success_html:' . $_lusterMarker, '');
$_lusterError    = (string) $_lusterSession->get('lstr_flash_error:' . $_lusterMarker,        '');
$_lusterOldEmail = (string) $_lusterSession->get('lstr_flash_old_email:' . $_lusterMarker,    '');
$_lusterSession->remove('lstr_flash_success_html:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_error:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_old_email:' . $_lusterMarker);

// ---------------------------------------------------------------------------
// Load KIM page URLs from settings (allow host-page override)
// ---------------------------------------------------------------------------

$_lusterSiteSettings = new SiteSettingsRepo($_lusterApp->getDatabase());
$_lusterKimUrls = $_lusterSiteSettings->getMany([
    "kim_url_signup", "kim_url_update", "kim_url_reset", "kim_url_list"
]);

// Host-page $luster_kim_*_url overrides are used as-is (they are already full URLs).
$_lusterKimConfig  = $_lusterApp->getConfig();
$_lusterKimSiteUrl = ((string) $_lusterKimConfig->get('site_url', '')) ?: (string) $_lusterKimConfig->get('app_url', '');

// Every KIM page's address, one rule for all of them (KimNav), for the KIM menu and the
// link tokens.
$_lusterKimNavUrls = KimNav::urls($_lusterKimUrls, $_lusterKimSiteUrl, [
    'list'   => $luster_kim_list_url ?? null,
    'signup' => $luster_kim_join_url ?? $luster_kim_signup_url ?? null, // the older name still works
    'update' => $luster_kim_update_url ?? null,
    'reset'  => $luster_kim_reset_url ?? null,
]);
// $luster_kim_nav = false leaves the menu out.
$_lusterKimNav     = ($luster_kim_nav ?? true) === false ? '' : KimNav::html($_lusterKimNavUrls, 'reset');
$_lusterLinkSignup = $_lusterKimNavUrls['signup'];
$_lusterLinkUpdate = $_lusterKimNavUrls['update'];
$_lusterLinkReset  = $_lusterKimNavUrls['reset'];
$_lusterLinkList   = $_lusterKimNavUrls['list'];

// The confirmation after a reset request or a new password, under the menu like every KIM page.
if ($_lusterSuccess !== '') {
    $_lusterSuccess = $_lusterKimNav . $_lusterSuccess . \Luster\Support\VisitorChecks::tag($_lusterApp);
    if ($luster_return ?? false) { return $_lusterSuccess; }
    echo $_lusterSuccess;
    return;
}

// ---------------------------------------------------------------------------
// 3. Render fragment (no layout wrapper)
// ---------------------------------------------------------------------------

$_lusterBaseUrl  = $_lusterApp->getBaseUrl();
$_lusterResetTpl = $_lusterSiteSettings->get('kim_reset_form_template') ?? '';
// Recovery URL for "request a new link" — prefer clean host-page URL (always
// same-domain), then explicit $luster_kim_reset_url override, then saved setting.
$_lusterResetRecoveryUrl = $_lusterRedirectToClean !== ''
    ? $_lusterRedirectToClean
    : (($luster_kim_reset_url ?? null) ?? ($_lusterLinkReset ?? ''));

if ($_lusterKimResetStep === 'confirm') {
    // --- Confirm step: validate token, show new-password form
    // $_lusterError is already populated from flash data consumed above.

    $_lusterRawToken   = trim((string) ($_GET['token'] ?? ''));
    $_lusterTokenValid = false;

    if ($_lusterRawToken === '') {
        $_lusterError = $_lusterError !== '' ? $_lusterError : 'Missing or invalid reset link.';
    } else {
        $_lusterResetRepo = new \Luster\Addons\Kim\KimPasswordResetRepo($_lusterApp->getDatabase());
        $_lusterTokenRow  = $_lusterResetRepo->findValidByToken(hash('sha256', $_lusterRawToken));
        if ($_lusterTokenRow !== null) {
            $_lusterTokenValid = true;
        } else {
            $_lusterError = $_lusterError !== '' ? $_lusterError : 'This reset link has expired or is invalid. Please request a new one.';
        }
    }

    $_lusterFb = $_lusterApp->getFormFieldBuilder();
    $_lusterF  = $_lusterFb->build([
        ['type' => 'password', 'name' => 'new_password',         'id' => 'kim-rc-password', 'label' => 'New Password',         'required' => true, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password'], 'hint' => 'Minimum 12 characters.'],
        ['type' => 'password', 'name' => 'new_password_confirm', 'id' => 'kim-rc-confirm',  'label' => 'Confirm New Password', 'required' => true, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password']],
    ], '');

    // Step 2 is never template-controlled — always the built-in hardcoded markup
    // (templates/default/addons/kim/reset-confirm.php), regardless of what's
    // saved in kim_reset_form_template. A misconfigured custom template can only
    // ever break the request step, never lock a member out of actually setting
    // their new password. Mirrors collective-update.php's Step 2.
    $_lusterFormHtml = null;

    $_lusterHtml = $_lusterApp->getView()->renderFragment('addons/kim/reset-confirm.php', [
        'form_action' => $_lusterRedirectToClean,
        'csrf_token'  => $_lusterApp->getCSRF()->token(),
        'guard_fields'=> $_lusterGuardFields,
        'errors'      => $_lusterError !== ''
            ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            : '',
        'token'       => $_lusterTokenValid ? $_lusterRawToken : '',
        'token_valid' => $_lusterTokenValid,
        'f'           => $_lusterF,
        'form_html'   => $_lusterFormHtml,
        'form_marker'       => $_lusterMarker,
        'reset_request_url' => $_lusterResetRecoveryUrl,
        'kim_nav'           => $_lusterKimNav,
        'base_url'          => $_lusterBaseUrl,
    ]);
} else {
    // --- Request step: email-entry form

    $_lusterWrapperTpl = '';

    $_lusterF = $_lusterApp->getFormFieldBuilder()->build([
        ['type' => 'email',  'name' => 'email',          'id' => 'kim-email',      'label' => 'Email',                          'required' => true, 'value' => $_lusterOldEmail, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'email']],
    ], $_lusterWrapperTpl);

    $_lusterFormHtml = null;
    if ($_lusterResetTpl !== '') {
        $_lusterTplOut = TemplateEngine::conditionals($_lusterResetTpl, [
            'step_email'    => true,
            'step_confirm'  => false,
            'token_valid'   => false,
            'token_invalid' => false,
        ]);
        // The menu and the page addresses, with their {if_...}, before the fields go in.
        $_lusterTplOut = KimNav::fill($_lusterTplOut, $_lusterKimNavUrls, $_lusterKimNav);
        $_lusterTokens = [
            '{site_name}'                    => View::e((string) $_lusterApp->getConfig()->get('site_name', 'Collective')),
            '{field_email}'                  => $_lusterF['email'],
            '{field_email_input}'            => $_lusterF['email_input'],
            '{submit_button}'                => '<button type="submit" class="fl-submit">Send Reset Link</button>',
            '{clear_button}'                 => '<button type="reset" class="fl-btn-secondary">Clear</button>',
            '{reset_request_url}'            => View::e($_lusterResetRecoveryUrl),
        ];
        $_lusterInner    = FormTemplateRenderer::expandTokens($_lusterTplOut, $_lusterTokens);
        $_lusterFormHtml = FormTemplateRenderer::wrapForm($_lusterInner, $_lusterRedirectToClean, $_lusterApp->getCSRF()->token(), $_lusterGuardFields, false, false, $_lusterMarker);
    }

    $_lusterHtml = $_lusterApp->getView()->renderFragment('addons/kim/reset.php', [
        'form_action' => $_lusterRedirectToClean,
        'csrf_token'  => $_lusterApp->getCSRF()->token(),
        'guard_fields'=> $_lusterGuardFields,
        'errors'      => $_lusterError !== ''
            ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            : '',
        'f'           => $_lusterF,
        'form_html'   => $_lusterFormHtml,
        'form_marker' => $_lusterMarker,
        'base_url'    => $_lusterBaseUrl,
        'theme_path'  => $_lusterBaseUrl . '/assets/default/',
        'link_update' => $_lusterLinkUpdate,
        'kim_nav'     => $_lusterKimNav,
    ]);
}


// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
