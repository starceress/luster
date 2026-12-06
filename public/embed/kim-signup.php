<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable KIM (Keep In Mind) List sign-up form. Allows visitors to register
 their interest in joining fanlistings that are not yet open. Renders a form
 with a fanlisting selector, name, email, URL, and password fields. The form
 self-posts to the host page and handles submission inline.

 $luster_kim_preselect_id picks a listing in the selector to start with, when
 the selector offers it. The fan's own answer, back after a failed send, wins.

 While the KIM add-on is switched off (Disable on the Add-ons page), this
 prints nothing and takes no sign-ups. The saved sign-ups stay put.
*/

declare(strict_types=1);

use Luster\Addons\Kim\KimFormLinks;
use Luster\Addons\Kim\KimNav;
use Luster\Addons\Kim\KimMemberRepo;
use Luster\Core\TemplateEngine;
use Luster\Core\View;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FormTemplateRenderer;

// ---------------------------------------------------------------------------
// 1. Bootstrap Luster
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

// Switched off: nothing on the page, and a form sent from a tab opened earlier
// is never handed to the controller, so nothing is saved or emailed. Before the
// session starts, so a switched-off form doesn't start one either.
if (!$_lusterApp->isAddonInstalled('Kim')) {
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

$luster_attribution = \Luster\Core\View::attribution();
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
$_lusterMarker = 'kim_signup';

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
    $response   = (new \Luster\Addons\Kim\Controllers\KimSignupController($_lusterApp))
        ->submit(new \Luster\Core\Request(), []);
    $_lusterUrl = $response->getRedirectUrl() ?? $_lusterRedirectTo;
    if (!headers_sent()) { header('Location: ' . $_lusterUrl, true, 302); exit; }
    echo '<script>window.location.replace(' . json_encode($_lusterUrl) . ');</script>';
    return;
}

// ---------------------------------------------------------------------------
// 2. Load fanlistings
// ---------------------------------------------------------------------------

$_lusterListingRepo = new ListingRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
$_lusterFanlistings = $_lusterListingRepo->getAll();

// ---------------------------------------------------------------------------
// 3. Consume flash data
// ---------------------------------------------------------------------------

$_lusterSession = $_lusterApp->getSession();
$_lusterSuccess = (string) $_lusterSession->get('lstr_flash_success_html:' . $_lusterMarker, '');
$_lusterError   = (string) $_lusterSession->get('lstr_flash_error:' . $_lusterMarker,        '');
$_lusterOld     = (array)  $_lusterSession->get('lstr_flash_old:' . $_lusterMarker,          []);
$_lusterSession->remove('lstr_flash_success_html:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_error:' . $_lusterMarker);
$_lusterSession->remove('lstr_flash_old:' . $_lusterMarker);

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
    'signup' => $luster_kim_signup_url ?? null,
    'update' => $luster_kim_update_url ?? null,
    'reset'  => $luster_kim_reset_url ?? null,
]);
// $luster_kim_nav = false leaves the menu out: this form shares its page with the KIM
// list, whose menu has Join KIM going down to it (#fl-kim-join).
$_lusterKimNavOff  = ($luster_kim_nav ?? true) === false;
$_lusterKimNav     = $_lusterKimNavOff ? '' : KimNav::html($_lusterKimNavUrls, 'signup');
$_lusterLinkSignup = $_lusterKimNavUrls['signup'];
$_lusterLinkUpdate = $_lusterKimNavUrls['update'];
// $_lusterLinkReset is for the visible Forgot Password links on this page only.
// The emailed setup-link URL is resolved by KimSignupController::issuePasswordSetupUrl()
// from the saved kim_url_reset setting — not from this per-page override. Design intent:
// per-page overrides control visible links; the emailed URL must be a single canonical
// address (the configured setting) valid for all users across all host pages.
// With nothing saved it's kim-reset.php, the same page the KIM Update form and every KIM email use.
$_lusterLinkReset  = $_lusterKimNavUrls['reset'];
$_lusterLinkList   = $_lusterKimNavUrls['list'];

// The confirmation after a sign-up, under the menu like every KIM page. A form that
// shares its page with the list stays under its confirmation instead, so the list's
// Join KIM always has the form to go to (and a fan can sign up for another listing).
if ($_lusterSuccess !== '' && !$_lusterKimNavOff) {
    $_lusterSuccess = $_lusterKimNav . $_lusterSuccess . \Luster\Support\VisitorChecks::tag($_lusterApp);
    if ($luster_return ?? false) { return $_lusterSuccess; }
    echo $_lusterSuccess;
    return;
}

// ---------------------------------------------------------------------------
// 4. Render fragment (no layout wrapper)
// ---------------------------------------------------------------------------

$_lusterBaseUrl = $_lusterApp->getBaseUrl();

$_lusterWrapperTpl = '';

// The listing picked in the dropdown: the fan's own answer when the form came back
// to them, else $luster_kim_preselect_id (a whole number). A number the dropdown
// doesn't offer picks nothing.
$_lusterPreselect = $luster_kim_preselect_id ?? null;
$_lusterPreselect = is_int($_lusterPreselect) || (is_string($_lusterPreselect) && ctype_digit($_lusterPreselect))
    ? (string) (int) $_lusterPreselect
    : '';
$_lusterChosen = (string) ($_lusterOld['fanlisting_id'] ?? '');
$_lusterChosen = $_lusterChosen !== '' ? $_lusterChosen : $_lusterPreselect;

// Ready-made HTML claims its own id, unique on the page (FormIds).
$_lusterFlSelectId = \Luster\Support\FormIds::claim('kim-fanlisting');
$_lusterFlSelectHtml = '<select class="fl-select" id="' . htmlspecialchars($_lusterFlSelectId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" name="fanlisting_id" required>'
                     . '<option value="">&#8212; Select a Listing &#8212;</option>';
foreach ($_lusterFanlistings as $_lusterFl) {
    $_lusterFlId       = htmlspecialchars((string) $_lusterFl->id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $_lusterFlTitle    = htmlspecialchars((string) $_lusterFl->subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $_lusterFlSelected = $_lusterChosen === (string) $_lusterFl->id ? ' selected' : '';
    $_lusterFlUpcoming = $_lusterFl->upcoming ? ' (upcoming)' : '';
    $_lusterFlSelectHtml .= "<option value=\"{$_lusterFlId}\"{$_lusterFlSelected}>{$_lusterFlTitle}{$_lusterFlUpcoming}</option>";
}
$_lusterFlSelectHtml .= '</select>';

// This form's own entry (FormGuard): the time check, and its question's answer.
$_lusterGuard       = new \Luster\Support\FormGuard($_lusterApp->getDatabase());
$_lusterFormId      = $_lusterGuard->open('kim_signup', 0);
$_lusterGuardFields = $_lusterGuard->fields($_lusterFormId);
$_lusterCaptchaQ = \Luster\Core\Captcha::getQuestion($_lusterFormId, 0, new \Luster\Support\FormQuestions($_lusterApp->getDatabase()));

$_lusterF = $_lusterApp->getFormFieldBuilder()->build([
    ['type' => 'text',     'name' => 'name',             'id' => 'kim-name',             'label' => 'Name',                     'required' => true,  'value' => (string) ($_lusterOld['name']  ?? ''), 'attrs' => ['maxlength' => '100', 'autocomplete' => 'name']],
    ['type' => 'url',      'name' => 'url',              'id' => 'kim-url',              'label' => 'Website URL (optional)',  'required' => false, 'value' => (string) ($_lusterOld['url']   ?? ''), 'attrs' => ['maxlength' => '500', 'placeholder' => 'https://', 'autocomplete' => 'url']],
    ['type' => 'email',    'name' => 'email',            'id' => 'kim-email',            'label' => 'Email',                    'required' => true,  'value' => (string) ($_lusterOld['email'] ?? ''), 'attrs' => ['maxlength' => '255', 'autocomplete' => 'email']],
    ['type' => 'select',   'name' => 'fanlisting_id',   'id' => $_lusterFlSelectId,       'label' => 'Fanlisting Interested In', 'required' => true,  'raw_input' => $_lusterFlSelectHtml],
    ['type' => 'password', 'name' => 'password',         'id' => 'kim-password',         'label' => 'Password (optional)',       'required' => false, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password'], 'hint' => 'Minimum 12 characters. If left blank, one will be generated for you.'],
    ['type' => 'password', 'name' => 'password_confirm', 'id' => 'kim-password-confirm', 'label' => 'Confirm Password',         'required' => false, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password']],
    ['type' => 'text',     'name' => 'captcha_answer',   'id' => 'kim-captcha',          'label' => 'Captcha: ' . $_lusterCaptchaQ, 'required' => true, 'attrs' => ['maxlength' => '100', 'autocomplete' => 'off']],
], $_lusterWrapperTpl);

$_lusterFormHtml     = null;
$_lusterSiteName     = (string) $_lusterApp->getConfig()->get('site_name', 'Luster');
$_lusterKimSignupTpl = $_lusterSiteSettings->get('kim_signup_form_template') ?? '';
if ($_lusterKimSignupTpl !== '') {
    $_lusterKimTokens = [
        '{site_name}'                        => View::e($_lusterSiteName),
        '{field_name}'                        => $_lusterF['name'],
        '{field_name_input}'                  => $_lusterF['name_input'],
        '{field_url}'                         => $_lusterF['url'],
        '{field_url_input}'                   => $_lusterF['url_input'],
        '{field_email}'                       => $_lusterF['email'],
        '{field_email_input}'                 => $_lusterF['email_input'],
        '{field_fanlisting_id}'               => $_lusterF['fanlisting_id'],
        '{field_fanlisting_id_input}'         => $_lusterF['fanlisting_id_input'],
        '{field_password}'                    => $_lusterF['password'],
        '{field_password_input}'              => $_lusterF['password_input'],
        '{field_password_confirm}'            => $_lusterF['password_confirm'],
        '{field_password_confirm_input}'      => $_lusterF['password_confirm_input'],
        '{captcha_block}'                     => $_lusterF['captcha_answer'],
        '{captcha_block_input}'               => $_lusterF['captcha_answer_input'] ?? '',
        '{captcha_question}'                  => htmlspecialchars($_lusterCaptchaQ, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{submit_button}'                     => '<button type="submit" class="fl-submit">Sign Up</button>',
        '{clear_button}'                      => '<button type="reset" class="fl-btn-secondary">Clear</button>',
        '{kim_update_url}'                    => View::e((string) $_lusterLinkUpdate),
        '{lost_password_url}'                 => View::e((string) $_lusterLinkReset),
        '{kim_list_url}'                      => View::e((string) $_lusterLinkList),
        '{kim_nav}'                           => $_lusterKimNav,
    ];
    $_lusterKimTplOut = TemplateEngine::conditionals($_lusterKimSignupTpl, KimFormLinks::signUpConditions(
        (string) $_lusterLinkUpdate,
        (string) $_lusterLinkReset,
        (string) $_lusterLinkList,
    ));
    $_lusterInnerHtml = FormTemplateRenderer::expandTokens($_lusterKimTplOut, $_lusterKimTokens);
    $_lusterFormHtml  = FormTemplateRenderer::wrapForm($_lusterInnerHtml, $_lusterRedirectTo, $_lusterApp->getCSRF()->token(), $_lusterGuardFields, false, false, $_lusterMarker);
}

$_lusterHtml = $_lusterApp->getView()->render('default/addons/kim/signup.php', [
    'form_action' => $_lusterRedirectTo,
    'csrf_token'  => $_lusterApp->getCSRF()->token(),
    'guard_fields'=> $_lusterGuardFields,
    'errors'      => $_lusterError !== ''
        ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
        : '',
    'old'         => $_lusterOld,
    'f'           => $_lusterF,
    'form_html'   => $_lusterFormHtml,
    'form_marker' => $_lusterMarker,
    'base_url'    => $_lusterBaseUrl,
    'theme_path'  => $_lusterBaseUrl . '/assets/default/',
    'link_update' => $_lusterLinkUpdate,
    'link_reset'  => $_lusterLinkReset,
    'link_list'   => $_lusterLinkList,
    'kim_nav'     => $_lusterKimNav,
    // Only on a form that shares its page with the list (above).
    'confirmation_html' => $_lusterSuccess,
]);


$_lusterHtml .= $luster_attribution;

// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
