<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable membership update form for a single fanlisting. Uses a two-step
 flow: visitors first sign in with their email and password, then the form
 re-renders pre-filled with their current member data for editing. Also
 supports permanent membership deletion via a checkbox. Includes a "Forgot
 your password?" link that can be overridden to point at the host site's
 own reset page.
*/

declare(strict_types=1);

use Luster\Core\Countries;
use Luster\Core\TemplateEngine;
use Luster\Core\View;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\MemberRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FormFieldBuilder;
use Luster\Support\FormIds;
use Luster\Support\FormTemplateRenderer;
use Luster\Support\ListingTemplateResolver;
use Luster\Support\MemberSignIn;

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
// Strip sign-out param so lstr_embed_return_to is always the clean host page URL
$_lusterRedirectTo = str_replace(
    ['?_luster_update_sign_out=1&', '&_luster_update_sign_out=1', '?_luster_update_sign_out=1'],
    ['?', '', ''],
    $_lusterRedirectTo,
);
$_lusterApp->getSession()->set('lstr_embed_return_to', $_lusterRedirectTo);
$_lusterMarker = 'update:' . $_lusterListingId;

// ---------------------------------------------------------------------------
// Sign-out handler — clears step-1 auth from session, then redirects
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['_luster_update_sign_out'] ?? '') === '1') {
    MemberSignIn::forget($_lusterApp->getSession(), $_lusterListingId);
    if (!headers_sent()) { header('Location: ' . $_lusterRedirectTo, true, 302); exit; }
    echo '<script>window.location.replace(' . json_encode($_lusterRedirectTo) . ');</script>';
    return;
}

// ---------------------------------------------------------------------------
// POST handler — process form submissions inline (self-post)
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['_luster_embed_form'] ?? '') !== $_lusterMarker) {
        if ($luster_return ?? false) { return ''; }
        return;
    }
    // Session-backed CSRF is validated first. When the PHP session has been lost
    // between sign-in and submit (broken cookie, GC, etc.), CSRF fails — but a
    // DB-backed form session token in POST is equivalent CSRF proof: it is a
    // 32-byte cryptographic random embedded by Luster's own form renderer, bound
    // to this listing + action, and single-use. That only holds with no sign-in,
    // because submit() doesn't look at the token otherwise, so a signed-in request
    // always needs a valid CSRF token. submit() still checks the token itself
    // before any action is taken.
    $hasFallbackToken = false;
    if (!$_lusterApp->getCSRF()->validate((string) ($_POST['_csrf'] ?? ''))) {
        $hasFallbackToken = MemberSignIn::formTokenExcusesCsrf($_lusterApp->getSession(), $_lusterListingId, $_POST);
        if (!$hasFallbackToken) {
            $_lusterApp->getSession()->set('lstr_flash_error:' . $_lusterMarker, 'Security check failed. Please reload the page and try again.');
            if (!headers_sent()) { header('Location: ' . $_lusterRedirectTo, true, 302); exit; }
            echo '<script>window.location.replace(' . json_encode($_lusterRedirectTo) . ');</script>';
            return;
        }
    }
    $_lusterAuthedNow = MemberSignIn::email($_lusterApp->getSession(), $_lusterListingId) !== '';
    if ($_lusterAuthedNow || $hasFallbackToken) {
        $response = (new \Luster\Controllers\Public\UpdateController($_lusterApp))
            ->submit(new \Luster\Core\Request(), ['id' => $_lusterListingId]);
    } else {
        $response = (new \Luster\Controllers\Public\UpdateController($_lusterApp))
            ->signIn(new \Luster\Core\Request(), ['id' => $_lusterListingId]);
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

$_lusterSettingsRepo    = new ListingSettingsRepo($_lusterApp->getDatabase());
$_lusterEmbedSettings   = $_lusterSettingsRepo->getResolvedEmbedSettings($_lusterListingId);
$_lusterGlobalDefaults  = $_lusterSettingsRepo->getGlobalFormUrlDefaults();

// ---------------------------------------------------------------------------
// 4. Consume flash data
// ---------------------------------------------------------------------------

$_lusterSession = $_lusterApp->getSession();
$_lusterSuccess = (string) $_lusterSession->get('lstr_flash_success_html:' . $_lusterMarker, '');
$_lusterError   = (string) $_lusterSession->get('lstr_flash_error:' . $_lusterMarker,        '');
$_lusterOld     = (array)  $_lusterSession->get('lstr_flash_old:' . $_lusterMarker,          []);
$_lusterSession->remove('lstr_flash_success_html:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_error:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_old:' . $_lusterMarker);

if ($_lusterSuccess !== '') {
    $_lusterSuccess .= \Luster\Support\VisitorChecks::tag($_lusterApp);
    if ($luster_return ?? false) { return $_lusterSuccess; }
    echo $_lusterSuccess;
    return;
}

// ---------------------------------------------------------------------------
// 5. Determine auth state
// ---------------------------------------------------------------------------

$_lusterBaseUrl    = rtrim((string) $_lusterApp->getConfig()->get('embed_base_url', ''), '/')
                   ?: $_lusterApp->getBaseUrl();
$_lusterAuthedEmail = MemberSignIn::email($_lusterSession, $_lusterListingId);
$_lusterSignedIn   = $_lusterAuthedEmail !== '';

// The member at this address has to be the one who signed in, before step 2 shows
// their details. Someone else can have got this address since.
if ($_lusterSignedIn) {
    $_lusterMemberRepo = new MemberRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
    // With no member table there's no member to show, so the sign-in form comes back,
    // and signing in says why.
    $_lusterMember     = $_lusterMemberRepo->hasTable($_lusterListing->dbprefix)
        ? $_lusterMemberRepo->getByEmail($_lusterListing->dbprefix, $_lusterAuthedEmail)
        : null;
    if ($_lusterMember === null || !MemberSignIn::matches(MemberSignIn::sessionStamp($_lusterSession, $_lusterListingId), $_lusterMember)) {
        $_lusterError = $_lusterMember !== null && $_lusterError === '' ? MemberSignIn::SIGN_IN_AGAIN : $_lusterError;
        MemberSignIn::forget($_lusterSession, $_lusterListingId);
        $_lusterSignedIn = false;
    }
}

// ---------------------------------------------------------------------------
// 6. Build "Forgot your password?" URL (step 1 only)
// ---------------------------------------------------------------------------

if (isset($luster_lost_password_url)) {
    $_lusterLostPasswordUrl = (string) $luster_lost_password_url;
} else {
    $_lusterResetPage = (string) ($_lusterEmbedSettings['form_url_reset'] ?? '');
    $_lusterResetGlobal = $_lusterGlobalDefaults['form_url_reset'] ?? '';
    $_lusterLostPasswordUrl = ($_lusterResetPage !== '' || $_lusterResetGlobal !== '')
        ? \Luster\Support\ListingFormUrlResolver::resolve($_lusterResetPage, $_lusterListing->url, $_lusterResetGlobal)
        : '';
}

// ---------------------------------------------------------------------------
// 7. Render fragment
// ---------------------------------------------------------------------------

$_lusterWrapperTpl    = $_lusterSettingsRepo->getWrapperTemplate($_lusterListingId) ?? '';
$_lusterGlobalTpls    = (new SiteSettingsRepo($_lusterApp->getDatabase()))->getGlobalTemplates();
$_lusterUpdResolved   = ListingTemplateResolver::resolve(
    $_lusterSettingsRepo->getUpdateFormTemplate($_lusterListingId),
    $_lusterGlobalTpls['listing_default_update_form_template'] ?? null,
    ListingSettingsRepo::defaultUpdateFormTemplate(),
);
$_lusterUpdateFormTpl = $_lusterUpdResolved['should_render_template'] ? $_lusterUpdResolved['value'] : '';
$_lusterFb            = $_lusterApp->getFormFieldBuilder();

if (!$_lusterSignedIn) {

    // --- Step 1: sign-in form
    $_lusterFormAction1  = $_lusterRedirectTo;
    $_lusterDescriptors = [
        ['type' => 'email',    'name' => 'email',    'id' => 'upd-email',    'label' => 'Email Address', 'required' => true, 'value' => (string) ($_lusterOld['email'] ?? ''), 'attrs' => ['maxlength' => '255', 'autocomplete' => 'email']],
        ['type' => 'password', 'name' => 'password', 'id' => 'upd-password', 'label' => 'Password',       'required' => true, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'current-password']],
    ];
    $_lusterF = $_lusterFb->build($_lusterDescriptors, $_lusterWrapperTpl);

    $_lusterFormHtml = null;
    if ($_lusterUpdateFormTpl !== '') {
        $_lusterProcessed = TemplateEngine::conditionals($_lusterUpdateFormTpl, [
            'not_signed_in' => true,
            'signed_in'     => false,
        ]);
        $_lusterTokens = [
            '{listing_title}'          => View::e((string) $_lusterListing->title),
            '{listing_subject}'        => View::e((string) $_lusterListing->subject),
            '{listing_url}'            => View::e((string) $_lusterListing->url),
            '{field_signin_email}'     => $_lusterF['email'],
            '{field_signin_password}'  => $_lusterF['password'],
            '{field_new_name}'         => '',
            '{field_new_email}'        => '',
            '{field_new_url}'          => '',
            '{field_new_country}'      => '',
            '{additional_fields}'      => '',
            '{field_password}'         => '',
            '{field_password_confirm}' => '',
            '{captcha_block}'          => '',
            '{captcha_block_input}'    => '',
            '{captcha_question}'       => '',
            '{field_remove}'           => '',
            '{submit_button}'          => '<button type="submit" class="fl-submit">Sign in</button>',
            '{clear_button}'           => '<button type="reset" class="fl-btn-secondary">Clear</button>',
            '{sign_out_url}'           => '#',
            '{field_email}'            => '',
            '{lost_password_url}'      => View::e($_lusterLostPasswordUrl),
        ];
        $_lusterInner    = FormTemplateRenderer::expandTokens($_lusterProcessed, $_lusterTokens);
        $_lusterFormHtml = FormTemplateRenderer::wrapForm($_lusterInner, $_lusterFormAction1, $_lusterApp->getCSRF()->token(), $_lusterGuardFields, false, false, $_lusterMarker);
    }

    $_lusterHtml = $_lusterApp->getView()->renderFragment('update.php', [
        'listing'           => $_lusterListing,
        'listing_title'      => $_lusterListing->title,
        'listing_url'       => $_lusterListing->url,
        'page_title'        => 'Update Membership',
        'signed_in'         => false,
        'sign_in_action'    => $_lusterFormAction1,
        'csrf_token'        => $_lusterApp->getCSRF()->token(),
        'guard_fields'      => $_lusterGuardFields,
        'form_marker'       => $_lusterMarker,
        'errors'            => $_lusterError !== ''
            ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            : '',
        'lost_password_url' => $_lusterLostPasswordUrl,
        'fields'            => [],
        'f'                 => $_lusterF,
        'form_html'         => $_lusterFormHtml,
        'base_url'          => $_lusterApp->getBaseUrl(),
        'theme_path'        => $_lusterApp->getBaseUrl() . '/assets/default/',
    ]);

} else {

    // --- Step 2: update form (authenticated)
    $_lusterFieldRepo    = new FieldRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
    $_lusterFields       = $_lusterFieldRepo->getFieldsForListing($_lusterListingId);
    // Ready-made HTML (the country list, the URL box, the delete box) claims its own
    // ids, unique on the page, and the labels point at them.
    $_lusterCountryId    = FormIds::claim('country');
    $_lusterUrlId        = FormIds::claim('upd-url');
    $_lusterDeleteId     = FormIds::claim('upd-delete-membership');
    $_lusterCountrySel   = Countries::buildSelect(
        (string) (($_lusterOld['country'] ?? '') !== '' ? $_lusterOld['country'] : $_lusterMember->country),
        $_lusterCountryId,
    );
    $_lusterFormAction2  = $_lusterRedirectTo;
    $_lusterSignOutUrl   = $_lusterRedirectTo
        . (str_contains($_lusterRedirectTo, '?') ? '&' : '?')
        . '_luster_update_sign_out=1';

    // Fallback form-session tokens issued at sign-in, embedded as hidden
    // fields so the form still submits if the session is lost before step 2.
    $_lusterFormTokenUpdate = (string) $_lusterSession->get(MemberSignIn::FORM_TOKEN_UPDATE . $_lusterListingId, '');
    $_lusterFormTokenDelete = (string) $_lusterSession->get(MemberSignIn::FORM_TOKEN_DELETE . $_lusterListingId, '');

    $_lusterUrlVal = htmlspecialchars(
        (string) (($_lusterOld['url'] ?? '') !== '' ? ($_lusterOld['url'] ?? '') : $_lusterMember->url),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8',
    );
    $_lusterUrlRaw = '<input class="fl-input" type="url" id="' . htmlspecialchars($_lusterUrlId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" name="url" value="' . $_lusterUrlVal . '" maxlength="500" placeholder="https://">'
                   . '<div class="fl-field-hint"><label><input type="checkbox" name="delete_url" value="1"> Remove my website URL</label></div>';

    $_lusterUpdOld     = [];
    $_lusterAnswersNow = $_lusterMember->answers($_lusterFields);
    foreach ($_lusterFields as $_lusterField) {
        $_lusterOldVal = $_lusterOld['field_' . $_lusterField->name] ?? null;
        $_lusterUpdOld['field_' . $_lusterField->name] = $_lusterOldVal !== null
            ? (is_array($_lusterOldVal) ? implode(',', array_map('strval', $_lusterOldVal)) : (string) $_lusterOldVal)
            : ($_lusterAnswersNow[$_lusterField->name] ?? '');
    }

    $_lusterDescriptors = [
        ['type' => 'text',     'name' => 'new_name',            'id' => 'upd-name',         'label' => 'New Name',             'required' => false, 'value' => (string) ($_lusterOld['new_name']  ?? ''), 'attrs' => ['maxlength' => '100', 'autocomplete' => 'name',         'placeholder' => $_lusterMember->name]],
        ['type' => 'email',    'name' => 'new_email',           'id' => 'upd-new-email',    'label' => 'New Email',            'required' => false, 'value' => (string) ($_lusterOld['new_email'] ?? ''), 'attrs' => ['maxlength' => '255',                                    'placeholder' => $_lusterMember->email]],
        ['type' => 'url',      'name' => 'url',                 'id' => $_lusterUrlId,      'label' => 'New Website URL',      'required' => false, 'raw_input' => $_lusterUrlRaw],
        ['type' => 'text',     'name' => 'country',             'id' => $_lusterCountryId,  'label' => 'New Country',          'required' => false, 'raw_input' => $_lusterCountrySel],
        ...$_lusterFb->descriptorsFromAdditionalFields($_lusterFields, $_lusterUpdOld, $_lusterAnswersNow),
        ['type' => 'password', 'name' => 'new_password',        'id' => 'upd-new-pass',     'label' => 'New Password',         'required' => false, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password'], 'hint' => 'Minimum 12 characters. Leave blank to keep current.'],
        ['type' => 'password', 'name' => 'new_password_confirm', 'id' => 'upd-confirm-pass', 'label' => 'Confirm New Password', 'required' => false, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password', 'placeholder' => 'Repeat new password']],
    ];
    $_lusterF = $_lusterFb->build($_lusterDescriptors, $_lusterWrapperTpl);

    // Step 2 is never template-controlled — always the built-in hardcoded markup
    // (templates/default/update.php's else-branch below), regardless of what's
    // saved in update_form_template. A misconfigured custom template can only
    // ever break the sign-in step, never lock a member out of actually editing
    // or deleting their membership. Mirrors collective-update.php's Step 2.
    $_lusterFormHtml = null;

    $_lusterHtml = $_lusterApp->getView()->renderFragment('update.php', [
        'listing'       => $_lusterListing,
        'listing_title'  => $_lusterListing->title,
        'listing_url'   => $_lusterListing->url,
        'page_title'    => 'Update Membership',
        'signed_in'     => true,
        'sign_out_url'  => $_lusterSignOutUrl,
        'form_action'   => $_lusterFormAction2,
        'csrf_token'    => $_lusterApp->getCSRF()->token(),
        'guard_fields'  => $_lusterGuardFields,
        'errors'        => $_lusterError !== ''
            ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            : '',
        'field_email'   => $_lusterMember->email,
        'fields'        => $_lusterFields,
        'f'             => $_lusterF,
        'form_html'     => $_lusterFormHtml,
        'form_marker'   => $_lusterMarker,
        'form_token_update' => $_lusterFormTokenUpdate,
        'form_token_delete' => $_lusterFormTokenDelete,
        'delete_box_id' => $_lusterDeleteId,
        'base_url'      => $_lusterApp->getBaseUrl(),
        'theme_path'    => $_lusterApp->getBaseUrl() . '/assets/default/',
    ]);

}


// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
