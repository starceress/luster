<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable fan code donation/submission form. Allows visitors to upload
 graphic codes (buttons/banners) for a specific fanlisting or for the
 collective. Submitted codes go into a pending queue for admin review.
 Includes CAPTCHA validation and MIME/size checks on the uploaded image file.
*/

declare(strict_types=1);

use Luster\Core\Captcha;
use Luster\Core\View;
use Luster\Repositories\CodesRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FormTemplateRenderer;
use Luster\Support\ListingTemplateResolver;

// ---------------------------------------------------------------------------
// 1. Resolve listing ID / collective mode
// ---------------------------------------------------------------------------

$_lusterRawListingId = isset($luster_fanlisting_id) ? (int) $luster_fanlisting_id : 0;
$_lusterIsCollective = ($_lusterRawListingId === 0);
$_lusterListingId    = $_lusterIsCollective ? null : $_lusterRawListingId;

// ---------------------------------------------------------------------------
// 2. Bootstrap Luster
// ---------------------------------------------------------------------------

$_lusterRoot = dirname(__DIR__, 2); // public/embed/ → public/ → project root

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
$_lusterApp = $_lusterApp ?? require $_lusterRoot . '/bootstrap.php';
$_lusterSessionError = View::startEmbedSession($_lusterApp->getSession());
if ($_lusterSessionError !== null) {
    if ($luster_return ?? false) {
        return $_lusterSessionError;
    }
    echo $_lusterSessionError;
    return;
}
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
$_lusterApp->getSession()->set('lstr_embed_return_to', $_lusterRedirectTo);
$_lusterMarker = 'codes_submit:' . $_lusterRawListingId;

// ---------------------------------------------------------------------------
// 3. Load listing (or collective identity)
// ---------------------------------------------------------------------------

$_lusterDb     = $_lusterApp->getDatabase();
$_lusterConfig = $_lusterApp->getConfig();

if ($_lusterIsCollective) {
    if (((new SiteSettingsRepo($_lusterDb))->get('collective_codes_submit_enabled') ?? '1') !== '1') {
        if ($luster_return ?? false) { return ''; }
        return;
    }
    $_lusterListing     = null;
    $_lusterListingName = (string) ($_lusterConfig->get('site_name', '') ?: 'Collective');
    $_lusterListingUrl  = '';
} else {
    $_lusterListingRepo = new ListingRepo($_lusterDb, $_lusterConfig);
    $_lusterListing     = $_lusterListingRepo->getById($_lusterListingId);

    if ($_lusterListing === null) {
        $_lusterHtml = '<p class="fl-errors">Luster embed error: listing #' . $_lusterListingId . ' not found.</p>';
        if ($luster_return ?? false) {
            return $_lusterHtml;
        }
        echo $_lusterHtml;
        return;
    }

    $_lusterListingName = $_lusterListing->title;
    $_lusterListingUrl  = $_lusterListing->url ?? '';

    $_lusterEmbedCfg = (new \Luster\Repositories\ListingSettingsRepo($_lusterDb))->getResolvedEmbedSettings($_lusterListingId);
    if (!($_lusterEmbedCfg['codes_submit_enabled'] ?? true)) {
        if ($luster_return ?? false) { return ''; }
        return;
    }
}

$_lusterSession   = $_lusterApp->getSession();
$_lusterBaseUrl   = rtrim($_lusterApp->getBaseUrl(), '/');
$_lusterEmbedBase = rtrim((string) $_lusterConfig->get('embed_base_url', ''), '/');
if ($_lusterEmbedBase === '') {
    $_lusterEmbedBase = $_lusterBaseUrl;
}

// Build form action — self-post back to host page (0 = collective)
$_lusterSubmitId   = $_lusterIsCollective ? 0 : $_lusterListingId;
$_lusterFormAction = $_lusterRedirectTo;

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
    $response   = (new \Luster\Controllers\Public\CodesSubmitController($_lusterApp))
        ->submit(new \Luster\Core\Request(), ['id' => $_lusterSubmitId]);
    $_lusterUrl = $response->getRedirectUrl() ?? $_lusterRedirectTo;
    if (!headers_sent()) { header('Location: ' . $_lusterUrl, true, 302); exit; }
    echo '<script>window.location.replace(' . json_encode($_lusterUrl) . ');</script>';
    return;
}

// ---------------------------------------------------------------------------
// 4. Consume flash
// ---------------------------------------------------------------------------

$_lusterSuccess = (string) $_lusterSession->get('lstr_flash_success_html:' . $_lusterMarker, '');
$_lusterError   = (string) $_lusterSession->get('lstr_flash_error:' . $_lusterMarker,        '');
$_lusterOld     = (array)  $_lusterSession->get('lstr_flash_old:' . $_lusterMarker,          []);
$_lusterSession->remove('lstr_flash_success_html:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_error:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_old:' . $_lusterMarker);

if ($_lusterSuccess !== '') {
    if (empty($_lusterInsideAnotherEmbed)) { $_lusterSuccess .= \Luster\Support\VisitorChecks::tag($_lusterApp); }
    if ($luster_return ?? false) { return $_lusterSuccess; }
    echo $_lusterSuccess;
    return;
}

// ---------------------------------------------------------------------------
// 5. Build wrapped fields and render
// ---------------------------------------------------------------------------

// This form's own entry (FormGuard): the time check, and its question's answer.
$_lusterGuard       = new \Luster\Support\FormGuard($_lusterApp->getDatabase());
$_lusterFormId      = $_lusterGuard->open('code_submit', $_lusterSubmitId);
$_lusterGuardFields = $_lusterGuard->fields($_lusterFormId);
$_lusterCaptchaQ = Captcha::getQuestion($_lusterFormId, $_lusterSubmitId, new \Luster\Support\FormQuestions($_lusterApp->getDatabase()));

if ($_lusterIsCollective) {
    $_lusterWrapperTpl = '';
} else {
    $_lusterCsSettingsRepo = new \Luster\Repositories\ListingSettingsRepo($_lusterDb);
    $_lusterWrapperTpl     = $_lusterCsSettingsRepo->getWrapperTemplate($_lusterListingId) ?? '';
}

$_lusterF = $_lusterApp->getFormFieldBuilder()->build([
    ['type' => 'file',  'name' => 'code_image',      'id' => 'code-image',  'label' => 'Upload Code',         'required' => true,  'attrs' => ['accept' => 'image/jpeg,image/png,image/gif,image/webp'], 'hint' => 'JPEG, PNG, GIF, or WebP. Max 500 KB.'],
    ['type' => 'text',  'name' => 'submitter_name',  'id' => 'sub-name',    'label' => 'Name',      'required' => true, 'value' => (string) ($_lusterOld['submitter_name']  ?? ''), 'attrs' => ['maxlength' => '150', 'autocomplete' => 'name']],
    ['type' => 'email', 'name' => 'submitter_email', 'id' => 'sub-email',   'label' => 'Email',               'required' => true,  'value' => (string) ($_lusterOld['submitter_email'] ?? ''), 'attrs' => ['maxlength' => '255', 'autocomplete' => 'email'], 'hint' => 'Used only to notify you when your code is approved.'],
    ['type' => 'url',   'name' => 'submitter_url',   'id' => 'sub-url',     'label' => 'Website URL (optional)',   'required' => false, 'value' => (string) ($_lusterOld['submitter_url']   ?? ''), 'attrs' => ['maxlength' => '255', 'placeholder' => 'https://', 'autocomplete' => 'url'], 'hint' => 'Displayed as a link on your donated code.'],
    ['type' => 'text',  'name' => 'captcha',         'id' => 'captcha',     'label' => 'Captcha: ' . $_lusterCaptchaQ, 'required' => true, 'attrs' => ['maxlength' => '100', 'autocomplete' => 'off']],
], $_lusterWrapperTpl);

$_lusterFormHtml = null;
if (!$_lusterIsCollective) {
    $_lusterGlobalTpls = (new SiteSettingsRepo($_lusterDb))->getGlobalTemplates();
    $_lusterCsResolved = ListingTemplateResolver::resolve(
        $_lusterCsSettingsRepo->getCodesSubmitFormTemplate($_lusterListingId),
        $_lusterGlobalTpls['listing_default_codes_submit_form_template'] ?? null,
        '',
    );
    $_lusterCsFormTpl  = $_lusterCsResolved['should_render_template'] ? $_lusterCsResolved['value'] : '';
    if ($_lusterCsFormTpl !== '') {
        $_lusterCsTokens = [
            '{listing_title}'               => View::e($_lusterListingName),
            '{listing_subject}'             => View::e((string) ($_lusterListing->subject ?? $_lusterListingName)),
            '{listing_url}'                 => View::e($_lusterListingUrl),
            '{field_code_image}'            => $_lusterF['code_image'],
            '{field_code_image_input}'      => $_lusterF['code_image_input'],
            '{field_submitter_name}'        => $_lusterF['submitter_name'],
            '{field_submitter_name_input}'  => $_lusterF['submitter_name_input'],
            '{field_submitter_email}'       => $_lusterF['submitter_email'],
            '{field_submitter_email_input}' => $_lusterF['submitter_email_input'],
            '{field_submitter_url}'         => $_lusterF['submitter_url'],
            '{field_submitter_url_input}'   => $_lusterF['submitter_url_input'],
            '{captcha_block}'               => $_lusterF['captcha'],
            '{captcha_block_input}'         => $_lusterF['captcha_input'],
            '{captcha_question}'            => View::e($_lusterCaptchaQ),
            '{submit_button}'               => '<button type="submit" class="fl-submit">Submit Code</button>',
            '{clear_button}'                => '<button type="reset" class="fl-btn-secondary">Clear</button>',
        ];
        $_lusterInnerHtml = FormTemplateRenderer::expandTokens($_lusterCsFormTpl, $_lusterCsTokens);
        $_lusterFormHtml  = FormTemplateRenderer::wrapForm(
            $_lusterInnerHtml,
            $_lusterFormAction,
            $_lusterApp->getCSRF()->token(),
            $_lusterGuardFields,
            true,
            false,
            $_lusterMarker,
        );
    }
} else {
    $_lusterCollectiveCsTpl = (new SiteSettingsRepo($_lusterDb))->get('collective_codes_submit_form_template');
    if ($_lusterCollectiveCsTpl !== null && trim($_lusterCollectiveCsTpl) !== '') {
        // The collective's own form: the listing tokens are the site, as on its Contact and
        // Affiliate Application forms.
        $_lusterCsTokens = [
            '{site_name}'                    => View::e($_lusterListingName),
            '{listing_title}'                => View::e($_lusterListingName),
            '{listing_subject}'              => View::e($_lusterListingName),
            '{listing_url}'                  => View::e((string) $_lusterConfig->get('site_url', '')),
            '{field_code_image}'            => $_lusterF['code_image'],
            '{field_code_image_input}'      => $_lusterF['code_image_input'],
            '{field_submitter_name}'        => $_lusterF['submitter_name'],
            '{field_submitter_name_input}'  => $_lusterF['submitter_name_input'],
            '{field_submitter_email}'       => $_lusterF['submitter_email'],
            '{field_submitter_email_input}' => $_lusterF['submitter_email_input'],
            '{field_submitter_url}'         => $_lusterF['submitter_url'],
            '{field_submitter_url_input}'   => $_lusterF['submitter_url_input'],
            '{captcha_block}'               => $_lusterF['captcha'],
            '{captcha_block_input}'         => $_lusterF['captcha_input'],
            '{captcha_question}'            => View::e($_lusterCaptchaQ),
            '{submit_button}'               => '<button type="submit" class="fl-submit">Submit Code</button>',
            '{clear_button}'                 => '<button type="reset" class="fl-btn-secondary">Clear</button>',
        ];
        $_lusterInnerHtml = FormTemplateRenderer::expandTokens($_lusterCollectiveCsTpl, $_lusterCsTokens);
        $_lusterFormHtml  = FormTemplateRenderer::wrapForm(
            $_lusterInnerHtml,
            $_lusterFormAction,
            $_lusterApp->getCSRF()->token(),
            $_lusterGuardFields,
            true,
            false,
            $_lusterMarker,
        );
    }
}

$_lusterHtml = $_lusterApp->getView()->renderFragment('codes-submit.php', [
    'listing'      => $_lusterListing,
    'listing_title' => $_lusterListingName,
    'listing_url'  => $_lusterListingUrl,
    'form_action'  => $_lusterFormAction,
    'csrf_token'   => $_lusterApp->getCSRF()->token(),
    'guard_fields' => $_lusterGuardFields,
    'errors'       => htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
    'f'            => $_lusterF,
    'form_html'    => $_lusterFormHtml,
    'form_marker'  => $_lusterMarker,
    'base_url'     => $_lusterBaseUrl,
]);


// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page. Drawn inside codes.php, it's that embed's to add: its
// page might not show this form at all.
if (empty($_lusterInsideAnotherEmbed)) {
    $_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);
}

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
