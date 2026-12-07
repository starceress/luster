<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable KIM (Keep In Mind) List update/management form. Uses a two-step
 flow: visitors first sign in with their email and password, then see a
 dashboard of all their KIM entries across every fanlisting where they can
 update details or remove entries. Sign-out is handled via a ?kim_signout=1
 query parameter on the host page.

 While the KIM add-on is switched off (Disable on the Add-ons page), this
 prints nothing and takes no sign-ins or changes. The saved entries stay put.
*/

declare(strict_types=1);

use Luster\Addons\Kim\KimFormLinks;
use Luster\Addons\Kim\KimMemberRepo;
use Luster\Addons\Kim\KimNav;
use Luster\Addons\Kim\KimSignIn;
use Luster\Core\Request;
use Luster\Core\TemplateEngine;
use Luster\Core\View;
use Luster\Repositories\ListingRepo;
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
// Strip ?kim_signout from the canonical redirect URL so it doesn't persist
$_lusterRedirectTo = preg_replace('/([?&])kim_signout=1(&|$)/', '$1', $_lusterRedirectTo);
$_lusterRedirectTo = rtrim(rtrim($_lusterRedirectTo, '?'), '&');
$_lusterApp->getSession()->set('lstr_embed_return_to', $_lusterRedirectTo);
// Flash messages are scoped to this single constant marker (not the two
// '_luster_embed_form' action values below) — sign-in and dashboard-save are
// two states of the SAME embed instance, sharing one flash slot.
$_lusterFlashMarker = 'kim_update';

// ---------------------------------------------------------------------------
// Sign-out — handled as a GET param to avoid needing a separate URL
// ---------------------------------------------------------------------------

if (isset($_GET['kim_signout'])) {
    KimSignIn::forget($_lusterApp->getSession());
    if (!headers_sent()) {
        header('Location: ' . $_lusterRedirectTo, true, 302);
        exit;
    }
    echo '<script>window.location.replace(' . json_encode($_lusterRedirectTo) . ');</script>';
    return;
}

// ---------------------------------------------------------------------------
// POST handler — route to controller based on embed form marker
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_lusterMarker = (string) ($_POST['_luster_embed_form'] ?? '');

    if (!in_array($_lusterMarker, ['kim_update_auth', 'kim_update_save'], true)) {
        if ($luster_return ?? false) { return ''; }
        return;
    }

    if (!$_lusterApp->getCSRF()->validate((string) ($_POST['_csrf'] ?? ''))) {
        $_lusterApp->getSession()->set('lstr_flash_error:' . $_lusterFlashMarker, 'Security check failed. Please reload the page and try again.');
        if (!headers_sent()) { header('Location: ' . $_lusterRedirectTo, true, 302); exit; }
        echo '<script>window.location.replace(' . json_encode($_lusterRedirectTo) . ');</script>';
        return;
    }

    $_lusterController = new \Luster\Addons\Kim\Controllers\KimUpdateController($_lusterApp);
    $_lusterRequest    = new Request();

    $_lusterResponse = match ($_lusterMarker) {
        'kim_update_auth' => $_lusterController->submitSignIn($_lusterRequest, []),
        'kim_update_save' => $_lusterController->submitSave($_lusterRequest,   []),
    };

    $_lusterUrl = $_lusterResponse->getRedirectUrl() ?? $_lusterRedirectTo;
    if (!headers_sent()) { header('Location: ' . $_lusterUrl, true, 302); exit; }
    echo '<script>window.location.replace(' . json_encode($_lusterUrl) . ');</script>';
    return;
}

// ---------------------------------------------------------------------------
// 2. Consume flash data
// ---------------------------------------------------------------------------

$_lusterSession = $_lusterApp->getSession();
$_lusterSuccess = (string) $_lusterSession->get('lstr_flash_success_html:' . $_lusterFlashMarker, '');
$_lusterError   = (string) $_lusterSession->get('lstr_flash_error:' . $_lusterFlashMarker,        '');
$_lusterSession->remove('lstr_flash_success_html:' . $_lusterFlashMarker);
$_lusterSession->remove('lstr_flash_error:' . $_lusterFlashMarker);
// What the fan typed and picked before an error sent the form back (never passwords).
$_lusterOld = $_lusterSession->get('lstr_flash_old:' . $_lusterFlashMarker);
$_lusterOld = is_array($_lusterOld) ? $_lusterOld : [];
$_lusterSession->remove('lstr_flash_old:' . $_lusterFlashMarker);

// ---------------------------------------------------------------------------
// 3. Load common settings
// ---------------------------------------------------------------------------

$_lusterSiteSettings = new SiteSettingsRepo($_lusterApp->getDatabase());
$_lusterKimUrls = $_lusterSiteSettings->getMany([
    'kim_url_signup', 'kim_url_update', 'kim_url_reset', 'kim_url_list',
]);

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
$_lusterKimNav    = ($luster_kim_nav ?? true) === false ? '' : KimNav::html($_lusterKimNavUrls, 'update');
$_lusterLinkReset = $_lusterKimNavUrls['reset'];
$_lusterLinkList  = $_lusterKimNavUrls['list'];

$_lusterBaseUrl = $_lusterApp->getBaseUrl();
$_lusterAuthedEmail = KimSignIn::email($_lusterSession);

// ---------------------------------------------------------------------------
// 4a. Dashboard — authenticated user
// ---------------------------------------------------------------------------

if ($_lusterAuthedEmail !== '') {
    $_lusterKimRepo     = new KimMemberRepo($_lusterApp->getDatabase());
    $_lusterListingRepo = new ListingRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
    $_lusterMembers     = KimSignIn::currentEntries($_lusterKimRepo, $_lusterSession);

    // If none of the entries this sign-in covers are left as they were, it has ended
    if ($_lusterMembers === []) {
        $_lusterAuthedEmail = '';
        $_lusterError       = $_lusterError !== '' ? $_lusterError : KimSignIn::SIGN_IN_AGAIN;
    } else {
        $_lusterEntries = [];
        foreach ($_lusterMembers as $_lusterMember) {
            $_lusterListing = $_lusterListingRepo->getById($_lusterMember->fanlistingId);
            $_lusterEntries[] = [
                'id'           => $_lusterMember->id,
                'fanlisting_id'=> $_lusterMember->fanlistingId,
                'listing_title' => $_lusterListing !== null
                    ? ($_lusterListing->subject ?: $_lusterListing->title)
                    : 'Listing #' . $_lusterMember->fanlistingId,
                'name'         => $_lusterMember->name,
                'url'          => $_lusterMember->url ?? '',
                'email'        => $_lusterMember->email,
                'pending'      => $_lusterMember->pending,
            ];
        }

        $_lusterF = $_lusterApp->getFormFieldBuilder()->build([
            ['type' => 'text',     'name' => 'new_name',             'id' => 'kim-new-name',             'label' => 'New Name',             'required' => false, 'value' => (string) ($_lusterOld['new_name'] ?? ''), 'attrs' => ['maxlength' => '100'], 'hint' => 'Leave blank to keep current'],
            ['type' => 'email',    'name' => 'new_email',            'id' => 'kim-new-email',            'label' => 'New Email',            'required' => false, 'value' => (string) ($_lusterOld['new_email'] ?? ''), 'attrs' => ['maxlength' => '255'], 'hint' => 'Leave blank to keep current'],
            ['type' => 'url',      'name' => 'new_url',              'id' => 'kim-new-url',              'label' => 'New Website URL',      'required' => false, 'value' => (string) ($_lusterOld['new_url'] ?? ''), 'attrs' => ['maxlength' => '500', 'placeholder' => 'https://'], 'hint' => 'Leave blank to keep current'],
            ['type' => 'password', 'name' => 'new_password',         'id' => 'kim-new-password',         'label' => 'New Password',         'required' => false, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password'], 'hint' => 'Minimum 12 characters. Leave blank to keep current.'],
            ['type' => 'password', 'name' => 'new_password_confirm', 'id' => 'kim-new-password-confirm', 'label' => 'Confirm New Password', 'required' => false, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'new-password']],
        ], '');

        $_lusterSignOutSep  = str_contains($_lusterRedirectTo, '?') ? '&' : '?';
        $_lusterSignOutUrl  = $_lusterRedirectTo . $_lusterSignOutSep . 'kim_signout=1';

        $_lusterHtml = $_lusterApp->getView()->render('default/addons/kim/update-dashboard.php', [
            'auth_email'         => $_lusterAuthedEmail,
            'entries'            => $_lusterEntries,
            // The entries picked before an error sent the form back; null = tick them all.
            'kept_entry_ids'     => array_key_exists('entry_ids', $_lusterOld) ? array_map('intval', (array) $_lusterOld['entry_ids']) : null,
            'save_action'        => $_lusterRedirectTo,
            'sign_out_url'       => $_lusterSignOutUrl,
            'csrf_token'         => $_lusterApp->getCSRF()->token(),
            'guard_fields'       => $_lusterGuardFields,
            'errors'             => $_lusterError !== ''
                ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
                : '',
            'success_html'       => $_lusterSuccess,
            'f'                  => $_lusterF,
            'save_form_marker'   => 'kim_update_save',
            'link_reset'         => $_lusterLinkReset,
            'link_list'          => $_lusterLinkList,
            'kim_nav'            => $_lusterKimNav,
            'base_url'           => $_lusterBaseUrl,
            'theme_path'         => $_lusterBaseUrl . '/assets/css/default/',
        ]);

        $_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);
        if ($luster_return ?? false) { return $_lusterHtml; }
        echo $_lusterHtml;
        return;
    }
}

// ---------------------------------------------------------------------------
// 4b. Sign-in form — not yet authenticated
// ---------------------------------------------------------------------------

$_lusterF = $_lusterApp->getFormFieldBuilder()->build([
    ['type' => 'email',    'name' => 'email',    'id' => 'kim-email',    'label' => 'Email',    'required' => true, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'email']],
    ['type' => 'password', 'name' => 'password', 'id' => 'kim-password', 'label' => 'Password', 'required' => true, 'attrs' => ['maxlength' => '255', 'autocomplete' => 'current-password']],
], '');

$_lusterFormHtml = null;
$_lusterUpdateTpl = $_lusterSiteSettings->get('kim_update_form_template') ?? '';
if ($_lusterUpdateTpl !== '') {
    $_lusterLostPwUrl = $_lusterLinkReset;
    // The older link rows' groups ({if_kim_any_link}), then the menu and the page
    // addresses (KimNav::fill()), before the fields go in.
    $_lusterTplOut    = TemplateEngine::conditionals($_lusterUpdateTpl, KimFormLinks::updateConditions(
        (string) $_lusterLostPwUrl,
        (string) $_lusterLinkList,
    ));
    $_lusterTplOut    = KimNav::fill($_lusterTplOut, $_lusterKimNavUrls, $_lusterKimNav);
    $_lusterTokens    = [
        '{site_name}'                        => View::e((string) $_lusterApp->getConfig()->get('site_name', 'Collective')),
        '{field_email}'                      => $_lusterF['email'],
        '{field_email_input}'                => $_lusterF['email_input'],
        '{field_password}'                   => $_lusterF['password'],
        '{field_password_input}'             => $_lusterF['password_input'],
        '{submit_button}'                    => '<button type="submit" class="fl-submit">Sign In</button>',
        '{clear_button}'                     => '<button type="reset" class="fl-btn-secondary">Clear</button>',
    ];
    $_lusterInner    = FormTemplateRenderer::expandTokens($_lusterTplOut, $_lusterTokens);
    $_lusterFormHtml = FormTemplateRenderer::wrapForm($_lusterInner, $_lusterRedirectTo, $_lusterApp->getCSRF()->token(), $_lusterGuardFields, false, false, 'kim_update_auth');
}

$_lusterHtml = $_lusterApp->getView()->render('default/addons/kim/update.php', [
    'form_action' => $_lusterRedirectTo,
    'csrf_token'  => $_lusterApp->getCSRF()->token(),
    'guard_fields'=> $_lusterGuardFields,
    'errors'      => $_lusterError !== ''
        ? '<p>' . htmlspecialchars($_lusterError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
        : '',
    'success_html'=> $_lusterSuccess,
    'f'           => $_lusterF,
    'form_html'   => $_lusterFormHtml,
    'form_marker' => 'kim_update_auth',
    'link_reset'  => $_lusterLinkReset,
    'link_list'   => $_lusterLinkList,
    'kim_nav'     => $_lusterKimNav,
    'base_url'    => $_lusterBaseUrl,
    'theme_path'  => $_lusterBaseUrl . '/assets/css/default/',
]);

$_lusterHtml .= $luster_attribution;

// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
