<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable join form for a single fanlisting. Drop this file into any external
 PHP page to render the join form as an HTML fragment, without Luster's own
 layout wrapper. The form self-posts to the host page URL and redirects back
 after submission, re-rendering with a flash success or error message inline.
 Supports CAPTCHA, additional fields, country selection, and the Rules gate.

 The rules come first: while the listing's rules ask fans to agree and this fan
 hasn't, this draws the rules gate in place of the form. The gate posts back to
 this same page (handled here, whatever $luster_redirect_url says, which is only
 for the join), and then the form shows. One gate a listing a page: with
 rules-gate.php on the page too, whichever comes first draws it (RulesGate).
*/

declare(strict_types=1);

use Luster\Addons\Rules\Controllers\RulesPublicController;
use Luster\Addons\Rules\RulesGate;
use Luster\Core\Captcha;
use Luster\Core\Countries;
use Luster\Core\TemplateEngine;
use Luster\Core\View;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FormFieldBuilder;
use Luster\Support\FormGuard;
use Luster\Support\FormIds;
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

// ---------------------------------------------------------------------------
// 2. Bootstrap Luster
// ---------------------------------------------------------------------------

$_lusterRoot = dirname(__DIR__, 2); // public/embed/ → public/ → project root

if (!is_file($_lusterRoot . '/vendor/autoload.php') || !is_file($_lusterRoot . '/config/app.php')) {
    $_lusterHtml = '<p class="fl-errors">Luster embed error: Luster is not installed correctly at <code>'
        . htmlspecialchars($_lusterRoot, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</code>.</p>';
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
$_lusterMarker = 'join:' . $_lusterListingId;
// The page's own address, relative like the default above: where the rules gate this
// draws (step 5) posts and comes back to, never $luster_redirect_url.
$_lusterSelfUrl = (string) ($_SERVER['REQUEST_URI'] ?? '/');

// ---------------------------------------------------------------------------
// POST handler — process form submissions inline (self-post)
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The rules gate drawn in place of the form posts back here with the gate's own
    // marker: taken before the "not my form" return below, unless a rules-gate.php
    // above already took it. Agreeing comes back to this page, where the form now shows.
    if (($_POST['_luster_embed_form'] ?? '') === RulesGate::marker($_lusterListingId) && RulesGate::claim($_lusterListingId)) {
        if (!$_lusterApp->getCSRF()->validate((string) ($_POST['_csrf'] ?? ''))) {
            $_lusterApp->getSession()->set('lstr_flash_error:' . $_lusterMarker, 'Security check failed. Please reload the page and try again.');
            $_lusterUrl = $_lusterSelfUrl;
        } elseif ($_lusterApp->isAddonInstalled('Rules')) {
            $_lusterUrl = (new RulesPublicController($_lusterApp))
                ->agree(new \Luster\Core\Request(), ['id' => $_lusterListingId], $_lusterSelfUrl)
                ->getRedirectUrl() ?? $_lusterSelfUrl;
        } else {
            // Switched off since the gate was drawn: nothing to agree to, and the form shows.
            $_lusterUrl = $_lusterSelfUrl;
        }
        if (!headers_sent()) { header('Location: ' . $_lusterUrl, true, 302); exit; }
        echo '<script>window.location.replace(' . json_encode($_lusterUrl) . ');</script>';
        return;
    }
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
    $response    = (new \Luster\Controllers\Public\JoinController($_lusterApp))
        ->submit(new \Luster\Core\Request(), ['id' => $_lusterListingId]);
    $_lusterUrl  = $response->getRedirectUrl() ?? $_lusterRedirectTo;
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

$_lusterFieldRepo     = new FieldRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
$_lusterFields        = $_lusterFieldRepo->getFieldsForListing($_lusterListingId);
$_lusterSettingsRepo  = new ListingSettingsRepo($_lusterApp->getDatabase());
$_lusterEmbedSettings = $_lusterSettingsRepo->getResolvedEmbedSettings($_lusterListingId);

// ---------------------------------------------------------------------------
// 4. Consume flash data (set by the controller after a failed POST)
// ---------------------------------------------------------------------------

$_lusterSession = $_lusterApp->getSession();
$_lusterSuccess = (string) $_lusterSession->get('lstr_flash_success_html:' . $_lusterMarker, '');
$_lusterError   = (string) $_lusterSession->get('lstr_flash_error:' . $_lusterMarker,        '');
$_lusterOld     = (array)  $_lusterSession->get('lstr_flash_old:' . $_lusterMarker,          []);
$_lusterSession->remove('lstr_flash_success_html:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_error:' . $_lusterMarker);
// The rules this fan still has to agree to, if any (step 5 draws them in place of the
// form). What a refused fan typed is used up by this draw, except while the rules gate
// still stands. A join sent before agreeing comes back here with the fan's answers, and
// then the fan agrees in the gate, which brings the page back a second time: the
// answers have to still be there for that draw.
$_lusterGateRules = RulesGate::stillToAgree($_lusterApp, $_lusterListingId);
if ($_lusterGateRules === null) {
    $_lusterSession->remove('lstr_flash_old:' . $_lusterMarker);
}

if ($_lusterSuccess !== '') {
    $_lusterSuccess .= \Luster\Support\VisitorChecks::tag($_lusterApp);
    if ($luster_return ?? false) { return $_lusterSuccess; }
    echo $_lusterSuccess;
    return;
}

// ---------------------------------------------------------------------------
// 5. The rules first: while this listing's rules ask fans to agree and this fan
//    hasn't, the gate in place of the form. It posts back to this page (above),
//    and once the fan agrees the form shows. A refused join's message goes above
//    it. When a rules-gate.php above already drew this listing's gate, no second
//    one: only that message, or exactly nothing. No FormGuard entry is made here,
//    and what a refused fan typed is kept for the form.
// ---------------------------------------------------------------------------

if ($_lusterGateRules !== null) {
    $_lusterHtml = $_lusterError !== ''
        ? '<div class="fl-embed fl-embed--join"><div class="fl-errors"><p>' . View::e($_lusterError) . '</p></div></div>'
        : '';
    if (RulesGate::claim($_lusterListingId)) {
        $_lusterHtml .= RulesGate::html($_lusterApp, $_lusterListingId, $_lusterGateRules, $_lusterSelfUrl, $_lusterSelfUrl);
    }
    if ($_lusterHtml !== '') {
        // The check for due emails, as below.
        $_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);
    }
    if ($luster_return ?? false) { return $_lusterHtml; }
    echo $_lusterHtml;
    return;
}

// ---------------------------------------------------------------------------
// 6. Build wrapped fields and render fragment (no layout wrapper)
// ---------------------------------------------------------------------------

$_lusterBaseUrl    = rtrim((string) $_lusterApp->getConfig()->get('embed_base_url', ''), '/')
                   ?: $_lusterApp->getBaseUrl();
$_lusterFormAction = $_lusterRedirectTo;
$_lusterWrapperTpl = $_lusterSettingsRepo->getWrapperTemplate($_lusterListingId) ?? '';

// This form's own entry (FormGuard): the time check, and its question's answer.
$_lusterGuard       = new FormGuard($_lusterApp->getDatabase());
$_lusterFormId      = $_lusterGuard->open('join', $_lusterListingId);
$_lusterGuardFields = $_lusterGuard->fields($_lusterFormId);
$_lusterCaptchaQ      = Captcha::getQuestion($_lusterFormId, $_lusterListingId, new \Luster\Support\FormQuestions($_lusterApp->getDatabase()));
// The country list is ready-made HTML, so it claims its own id (unique on the page)
// and the Country label points at it.
$_lusterCountryId     = FormIds::claim('country');
$_lusterCountrySel    = Countries::buildSelect((string) ($_lusterOld['country'] ?? ''), $_lusterCountryId);
$_lusterCountryEnabled = (bool) ($_lusterEmbedSettings['country_field_enabled'] ?? true);
$_lusterFb         = $_lusterApp->getFormFieldBuilder();
$_lusterDescriptors = [
    ['type' => 'text',     'name' => 'name',             'id' => 'join-name',             'label' => 'Name',             'required' => true,  'value' => (string) ($_lusterOld['name']  ?? ''), 'attrs' => ['maxlength' => '100', 'autocomplete' => 'name']],
    ['type' => 'email',    'name' => 'email',            'id' => 'join-email',            'label' => 'Email',            'required' => true,  'value' => (string) ($_lusterOld['email'] ?? ''), 'attrs' => ['maxlength' => '255', 'autocomplete' => 'email']],
    ['type' => 'url',      'name' => 'url',              'id' => 'join-url',              'label' => 'Website URL (optional)',      'required' => false, 'value' => (string) ($_lusterOld['url']   ?? ''), 'attrs' => ['maxlength' => '500', 'placeholder' => 'https://', 'autocomplete' => 'url']],
    ['type' => 'text',     'name' => 'country',          'id' => $_lusterCountryId,       'label' => 'Country',          'required' => $_lusterCountryEnabled, 'raw_input' => $_lusterCountrySel],
    ...$_lusterFb->descriptorsFromAdditionalFields($_lusterFields, $_lusterOld),
    ['type' => 'password', 'name' => 'password',         'id' => 'join-password',         'label' => 'Password (optional)',         'required' => false, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password'], 'hint' => 'Minimum 12 characters. If left blank, one will be generated for you.'],
    ['type' => 'password', 'name' => 'password_confirm', 'id' => 'join-password-confirm', 'label' => 'Confirm Password', 'required' => false, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password']],
    ['type' => 'text',     'name' => 'captcha_answer',   'id' => 'join-captcha',          'label' => 'Captcha: ' . $_lusterCaptchaQ, 'required' => true, 'attrs' => ['maxlength' => '100', 'autocomplete' => 'off']],
];
$_lusterF = $_lusterFb->build($_lusterDescriptors, $_lusterWrapperTpl);

// The links under the form ("Already a member?"): the listing's Update and Password
// Reset pages. A host page's own $luster_update_url / $luster_lost_password_url wins,
// and a blank one leaves that link out.
$_lusterGlobalFormUrls  = $_lusterSettingsRepo->getGlobalFormUrlDefaults();
$_lusterUpdateUrl       = ListingFormLinks::url(
    isset($luster_update_url) ? (string) $luster_update_url : null,
    (string) ($_lusterEmbedSettings['form_url_update'] ?? ''),
    (string) ($_lusterGlobalFormUrls['form_url_update'] ?? ''),
    (string) $_lusterListing->url,
);
$_lusterLostPasswordUrl = ListingFormLinks::url(
    isset($luster_lost_password_url) ? (string) $luster_lost_password_url : null,
    (string) ($_lusterEmbedSettings['form_url_reset'] ?? ''),
    (string) ($_lusterGlobalFormUrls['form_url_reset'] ?? ''),
    (string) $_lusterListing->url,
);

$_lusterFormHtml     = null;
$_lusterGlobalTpls   = (new SiteSettingsRepo($_lusterApp->getDatabase()))->getGlobalTemplates();
$_lusterJoinResolved = ListingTemplateResolver::resolve(
    $_lusterSettingsRepo->getJoinFormTemplate($_lusterListingId),
    $_lusterGlobalTpls['listing_default_join_form_template'] ?? null,
    '',
);
$_lusterJoinFormTpl  = $_lusterJoinResolved['should_render_template'] ? $_lusterJoinResolved['value'] : '';
if ($_lusterJoinFormTpl !== '') {
    $_lusterAdditionalFieldsHtml      = implode("\n", array_map(
        fn($field) => $_lusterF['field_' . $field->name] ?? '', $_lusterFields,
    ));
    $_lusterAdditionalFieldsInputHtml = implode("\n", array_map(
        fn($field) => $_lusterF['field_' . $field->name . '_input'] ?? '', $_lusterFields,
    ));

    $_lusterTokens = [
        '{listing_title}'                => View::e($_lusterListing->title),
        '{listing_subject}'              => View::e($_lusterListing->subject),
        '{listing_url}'                  => View::e($_lusterListing->url),
        '{field_name}'                    => $_lusterF['name'],
        '{field_name_input}'              => $_lusterF['name_input'],
        '{field_email}'                   => $_lusterF['email'],
        '{field_email_input}'             => $_lusterF['email_input'],
        '{field_url}'                     => $_lusterF['url'],
        '{field_url_input}'               => $_lusterF['url_input'],
        '{field_country}'                 => $_lusterCountryEnabled ? $_lusterF['country'] : '',
        '{field_country_input}'           => $_lusterCountryEnabled ? $_lusterF['country_input'] : '',
        '{additional_fields}'             => $_lusterAdditionalFieldsHtml,
        '{additional_fields_input}'       => $_lusterAdditionalFieldsInputHtml,
        '{field_password}'                => $_lusterF['password'],
        '{field_password_input}'          => $_lusterF['password_input'],
        '{field_password_confirm}'        => $_lusterF['password_confirm'],
        '{field_password_confirm_input}'  => $_lusterF['password_confirm_input'],
        '{captcha_block}'                 => $_lusterF['captcha_answer'],
        '{captcha_block_input}'           => $_lusterF['captcha_answer_input'],
        '{captcha_question}'              => View::e($_lusterCaptchaQ),
        '{submit_button}'                 => '<button type="submit" class="fl-submit">Join Listing</button>',
        '{clear_button}'                  => '<button type="reset" class="fl-btn-secondary">Clear Form</button>',
        '{update_url}'                    => View::e($_lusterUpdateUrl),
        '{lost_password_url}'             => View::e($_lusterLostPasswordUrl),
    ];

    // Conditions first, on the owner's own text, before any field HTML goes in.
    $_lusterJoinFormTpl = TemplateEngine::conditionals(
        $_lusterJoinFormTpl,
        ListingFormLinks::joinConditions($_lusterUpdateUrl, $_lusterLostPasswordUrl),
    );
    $_lusterInnerHtml = FormTemplateRenderer::expandTokens($_lusterJoinFormTpl, $_lusterTokens);
    $_lusterFormHtml  = FormTemplateRenderer::wrapForm(
        $_lusterInnerHtml,
        $_lusterFormAction,
        $_lusterApp->getCSRF()->token(),
        $_lusterGuardFields,
        false,
        false,
        $_lusterMarker,
    );
}

$_lusterHtml = $_lusterApp->getView()->renderFragment('join.php', [
    'listing'               => $_lusterListing,
    'listing_title'          => $_lusterListing->title,
    'listing_url'           => $_lusterListing->url,
    'page_title'            => 'Join',
    'form_action'           => $_lusterFormAction,
    'csrf_token'            => $_lusterApp->getCSRF()->token(),
    'guard_fields'          => $_lusterGuardFields,
    'errors'                => $_lusterError !== ''
        ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
        : '',
    'fields'                => $_lusterFields,
    'f'                     => $_lusterF,
    'base_url'              => $_lusterApp->getBaseUrl(),
    'theme_path'            => $_lusterApp->getBaseUrl() . '/assets/default/',
    'country_field_enabled' => $_lusterCountryEnabled,
    'form_html'             => $_lusterFormHtml,
    'form_marker'           => $_lusterMarker,
    'update_url'            => $_lusterUpdateUrl,
    'lost_password_url'     => $_lusterLostPasswordUrl,
]);


// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
