<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable password reset form for a single fanlisting. Handles both steps of
 the reset flow inline: the initial email-entry form and the new-password
 confirmation form (triggered automatically when a ?token= query parameter is
 present in the URL). The form self-posts to the host page and redirects back
 after each step, rendering flash messages inline.
*/

declare(strict_types=1);

use Luster\Core\TemplateEngine;
use Luster\Core\View;
use Luster\Repositories\FanPasswordResetRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FormTemplateRenderer;
use Luster\Support\ListingFormLinks;
use Luster\Support\ListingTemplateResolver;

// ---------------------------------------------------------------------------
// 1. Validate the required variable
// ---------------------------------------------------------------------------

$_lusterListingId = (int) ($luster_fanlisting_id ?? 0);

if ($_lusterListingId === 0) {
    $_lusterHtml = '<p class="fl-errors">Luster embed error: <code>$luster_fanlisting_id</code> is not set.</p>';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

$_lusterStep = (isset($_GET['token']) && $_GET['token'] !== '') ? 'confirm' : 'request';

// ---------------------------------------------------------------------------
// 2. Bootstrap Luster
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
// Strip the token param so post-reset redirects don't land on the consumed-token confirm step
$_lusterRedirectTo = (string) preg_replace('/([?&])token=[^&]*&?/', '$1', $_lusterRedirectTo);
$_lusterRedirectTo = rtrim($_lusterRedirectTo, '?&');
$_lusterApp->getSession()->set('lstr_embed_return_to', $_lusterRedirectTo);
$_lusterMarker = 'reset:' . $_lusterListingId;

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
        if (!headers_sent()) { header('Location: ' . $_lusterRedirectTo, true, 302); exit; }
        echo '<script>window.location.replace(' . json_encode($_lusterRedirectTo) . ');</script>';
        return;
    }
    if (isset($_POST['token']) && $_POST['token'] !== '') {
        $response = (new \Luster\Controllers\Public\ResetController($_lusterApp))
            ->submitConfirm(new \Luster\Core\Request(), ['id' => $_lusterListingId]);
    } else {
        $response = (new \Luster\Controllers\Public\ResetController($_lusterApp))
            ->submit(new \Luster\Core\Request(), ['id' => $_lusterListingId]);
    }
    $_lusterUrl = $response->getRedirectUrl() ?? $_lusterRedirectTo;
    if (!headers_sent()) { header('Location: ' . $_lusterUrl, true, 302); exit; }
    echo '<script>window.location.replace(' . json_encode($_lusterUrl) . ');</script>';
    return;
}

// ---------------------------------------------------------------------------
// 3. Load listing data
// ---------------------------------------------------------------------------

$_lusterListingRepo = new ListingRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
$_lusterListing     = $_lusterListingRepo->getById($_lusterListingId);

if ($_lusterListing === null) {
    $_lusterHtml = '<p class="fl-errors">Luster embed error: listing #' . $_lusterListingId . ' not found.</p>';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

// ---------------------------------------------------------------------------
// 4. Render the appropriate step
// ---------------------------------------------------------------------------

$_lusterBaseUrl = rtrim((string) $_lusterApp->getConfig()->get('embed_base_url', ''), '/')
                ?: $_lusterApp->getBaseUrl();

if ($_lusterStep === 'confirm') {
    // --- Confirm step: validate token, show new-password form

    $_lusterRawToken = trim((string) ($_GET['token'] ?? ''));

    // Consume flash error from a previous confirm-step POST redirect
    $_lusterConfirmSession = $_lusterApp->getSession();
    $_lusterFlashErr       = (string) $_lusterConfirmSession->get('lstr_flash_error:' . $_lusterMarker, '');
    $_lusterConfirmSession->remove('lstr_flash_error:' . $_lusterMarker);

    $_lusterError    = $_lusterFlashErr;
    $_lusterTokenValid = false;

    if ($_lusterRawToken === '') {
        $_lusterError = $_lusterError !== '' ? $_lusterError : 'Missing or invalid reset link.';
    } else {
        $_lusterResetRepo = new FanPasswordResetRepo($_lusterApp->getDatabase());
        $_lusterTokenRow  = $_lusterResetRepo->findValidByToken(hash('sha256', $_lusterRawToken));

        if ($_lusterTokenRow === null || (int) $_lusterTokenRow['fanlisting_id'] !== $_lusterListingId) {
            $_lusterError = $_lusterError !== '' ? $_lusterError : 'This reset link has expired or is invalid. Please request a new one.';
        } else {
            $_lusterTokenValid = true;
        }
    }

    $_lusterSettingsRepo    = new ListingSettingsRepo($_lusterApp->getDatabase());
    $_lusterGlobalDefaults  = $_lusterSettingsRepo->getGlobalFormUrlDefaults();
    $_lusterWrapperTpl      = $_lusterSettingsRepo->getWrapperTemplate($_lusterListingId) ?? '';
    $_lusterFb            = $_lusterApp->getFormFieldBuilder();
    $_lusterF             = $_lusterFb->build([
        ['type' => 'password', 'name' => 'new_password',        'id' => 'rc-password', 'label' => 'New Password',         'required' => true, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password'], 'hint' => 'Minimum 12 characters.'],
        ['type' => 'password', 'name' => 'new_password_confirm', 'id' => 'rc-confirm',  'label' => 'Confirm New Password', 'required' => true, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password']],
    ], $_lusterWrapperTpl);
    $_lusterFormAction2   = $_lusterRedirectTo;
    $_lusterEmbedSettings = $_lusterSettingsRepo->getResolvedEmbedSettings($_lusterListingId);
    $_lusterResetUrl      = \Luster\Support\ListingFormUrlResolver::resolve(
        (string) ($_lusterEmbedSettings['form_url_reset'] ?? ''),
        $_lusterListing->url,
        $_lusterGlobalDefaults['form_url_reset'],
    );

    // Step 2 is never template-controlled — always the built-in hardcoded markup
    // (templates/default/reset_confirm.php), regardless of what's saved in
    // reset_form_template. A misconfigured custom template can only ever break
    // the request step, never lock a member out of actually setting their new
    // password. Mirrors collective-update.php's Step 2.
    $_lusterFormHtml = null;

    $_lusterHtml = $_lusterApp->getView()->renderFragment('reset_confirm.php', [
        'listing'      => $_lusterListing,
        'listing_title' => $_lusterListing->title,
        'listing_url'  => $_lusterListing->url,
        'page_title'   => 'Set New Password',
        'form_action'  => $_lusterFormAction2,
        'reset_url'    => $_lusterResetUrl,
        'csrf_token'   => $_lusterApp->getCSRF()->token(),
        'guard_fields' => $_lusterGuardFields,
        'errors'       => $_lusterError !== ''
            ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            : '',
        'token'        => $_lusterTokenValid ? $_lusterRawToken : '',
        'token_valid'  => $_lusterTokenValid,
        'f'            => $_lusterF,
        'form_html'    => $_lusterFormHtml,
        'form_marker'  => $_lusterMarker,
        'base_url'     => $_lusterApp->getBaseUrl(),
        'theme_path'   => $_lusterApp->getBaseUrl() . '/assets/default/',
    ]);
} else {
    // --- Request step: email entry form

    $_lusterSession  = $_lusterApp->getSession();
    $_lusterSuccess  = (string) $_lusterSession->get('lstr_flash_success_html:' . $_lusterMarker, '');
    $_lusterError    = (string) $_lusterSession->get('lstr_flash_error:' . $_lusterMarker,        '');
    $_lusterOldEmail = (string) $_lusterSession->get('lstr_flash_old_email:' . $_lusterMarker,    '');
    $_lusterSession->remove('lstr_flash_success_html:' . $_lusterMarker);
    $_lusterSession->remove('lstr_flash_error:' . $_lusterMarker);
    $_lusterSession->remove('lstr_flash_old_email:' . $_lusterMarker);

    if ($_lusterSuccess !== '') {
        $_lusterSuccess .= \Luster\Support\VisitorChecks::tag($_lusterApp);
        if ($luster_return ?? false) { return $_lusterSuccess; }
        echo $_lusterSuccess;
        return;
    }

    $_lusterSettingsRepo2 = new ListingSettingsRepo($_lusterApp->getDatabase());
    $_lusterWrapperTpl2   = $_lusterSettingsRepo2->getWrapperTemplate($_lusterListingId) ?? '';
    $_lusterGlobalTpls2   = (new SiteSettingsRepo($_lusterApp->getDatabase()))->getGlobalTemplates();
    $_lusterRstResolved2  = ListingTemplateResolver::resolve(
        $_lusterSettingsRepo2->getResetFormTemplate($_lusterListingId),
        $_lusterGlobalTpls2['listing_default_reset_form_template'] ?? null,
        ListingSettingsRepo::defaultResetFormTemplate(),
    );
    $_lusterResetFormTpl2 = $_lusterRstResolved2['should_render_template'] ? $_lusterRstResolved2['value'] : '';

    // The "Back to Update" link under the form: the listing's Update page. A host
    // page's own $luster_update_url wins, and a blank one leaves the link out.
    $_lusterEmbedSettings2 = $_lusterSettingsRepo2->getResolvedEmbedSettings($_lusterListingId);
    $_lusterGlobalUrls2    = $_lusterSettingsRepo2->getGlobalFormUrlDefaults();
    $_lusterUpdateUrl      = ListingFormLinks::url(
        isset($luster_update_url) ? (string) $luster_update_url : null,
        (string) ($_lusterEmbedSettings2['form_url_update'] ?? ''),
        (string) ($_lusterGlobalUrls2['form_url_update'] ?? ''),
        (string) $_lusterListing->url,
    );
    $_lusterFormAction1   = $_lusterRedirectTo;
    $_lusterF             = $_lusterApp->getFormFieldBuilder()->build([
        ['type' => 'email', 'name' => 'email',          'id' => 'rst-email',   'label' => 'Email',    'required' => true, 'value' => $_lusterOldEmail, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'email']],
    ], $_lusterWrapperTpl2);

    $_lusterFormHtml1 = null;
    if ($_lusterResetFormTpl2 !== '') {
        $_lusterProcessed1 = TemplateEngine::conditionals($_lusterResetFormTpl2, [
            'step_email'    => true,
            'step_confirm'  => false,
            'token_valid'   => false,
            'token_invalid' => false,
        ] + ListingFormLinks::resetConditions($_lusterUpdateUrl));
        $_lusterTokens1 = [
            '{listing_title}'             => View::e((string) $_lusterListing->title),
            '{listing_subject}'           => View::e((string) $_lusterListing->subject),
            '{listing_url}'               => View::e((string) $_lusterListing->url),
            '{field_email}'               => $_lusterF['email'],
            '{field_email_input}'         => $_lusterF['email_input'],
            '{captcha_block}'             => '',
            '{captcha_block_input}'       => '',
            '{captcha_question}'          => '',
            '{field_new_password}'        => '',
            '{field_new_password_confirm}' => '',
            '{reset_request_url}'         => View::e($_lusterFormAction1),
            '{update_url}'                => View::e($_lusterUpdateUrl),
            '{submit_button}'             => '<button type="submit" class="fl-submit">Send Reset Link</button>',
            '{clear_button}'              => '<button type="reset" class="fl-btn-secondary">Clear</button>',
        ];
        $_lusterInner1    = FormTemplateRenderer::expandTokens($_lusterProcessed1, $_lusterTokens1);
        $_lusterFormHtml1 = FormTemplateRenderer::wrapForm($_lusterInner1, $_lusterFormAction1, $_lusterApp->getCSRF()->token(), $_lusterGuardFields, false, false, $_lusterMarker);
    }

    $_lusterHtml = $_lusterApp->getView()->renderFragment('reset.php', [
        'listing'      => $_lusterListing,
        'listing_title' => $_lusterListing->title,
        'listing_url'  => $_lusterListing->url,
        'page_title'   => 'Reset Password',
        'form_action'  => $_lusterFormAction1,
        'update_url'   => $_lusterUpdateUrl,
        'csrf_token'   => $_lusterApp->getCSRF()->token(),
        'guard_fields' => $_lusterGuardFields,
        'errors'       => $_lusterError !== ''
            ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            : '',
        'f'            => $_lusterF,
        'form_html'    => $_lusterFormHtml1,
        'form_marker'  => $_lusterMarker,
        'base_url'     => $_lusterApp->getBaseUrl(),
        'theme_path'   => $_lusterApp->getBaseUrl() . '/assets/default/',
    ]);
}


// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
