<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable rules gate fragment. Place this BEFORE the join embed on your
 page to enforce a "read and agree to the rules" step. Returns the rules
 gate HTML (checkbox or button) if the fan has not yet agreed to the current
 rule version, or an empty string if no gate is needed (rules disabled, no
 rules set, or already agreed this session).

 While the Rules add-on is switched off (Disable on the Add-ons page), this
 always gives back and prints exactly nothing, so a page that shows the join
 form when the gate is empty shows it. The saved rules stay put.
*/

declare(strict_types=1);

use Luster\Addons\Rules\RuleSet;
use Luster\Addons\Rules\RulesRepo;
use Luster\Core\View;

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

// Switched off: exactly nothing, whatever rules are saved, so "no gate, show the
// join form" still works, and an agreement sent from a tab opened earlier is
// never handed to the controller. Before the session starts, so a switched-off
// gate doesn't start one either.
if (!$_lusterApp->isAddonInstalled('Rules')) {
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

// ---------------------------------------------------------------------------
// 3. Determine the current URL (self-post target) and the return URL
//    (where the fan is redirected after clicking "Agree"). These are two
//    different things for this embed specifically: unlike join.php/update.php/
//    contact.php (which normally self-post and redirect to the same page),
//    the rules gate's whole purpose is to sit on one page (e.g. rules.php) and
//    send the fan on to a *different* page (e.g. join.php) once they agree —
//    exactly what samples/listing/rules.php demonstrates. The form must always
//    self-post back to the gate's own current URL regardless of where
//    $luster_redirect_url points, otherwise the agreement POST lands on the
//    redirect target's embed file instead (which doesn't recognize this
//    embed's rules_gate:{id} marker and silently discards it) and the
//    agreement is never recorded.
// ---------------------------------------------------------------------------

// Relative, not scheme://host/path - deliberately never trusts the
// client-supplied Host header. A relative Location: header and a relative
// <form action> both resolve against whatever page the browser is actually
// on, so this works identically for every legitimate embed on any domain
// without needing to know/validate the host at all.
$_lusterSelfUrl = (string) ($_SERVER['REQUEST_URI'] ?? '/');

$_lusterRedirectTo = (string) ($luster_redirect_url ?? '');
if ($_lusterRedirectTo === '') {
    $_lusterRedirectTo = $_lusterSelfUrl;
} elseif (
    !preg_match('#^https?://#i', $_lusterRedirectTo)
    && !str_starts_with($_lusterRedirectTo, '//')
    && !str_starts_with($_lusterRedirectTo, '/')
) {
    // Resolve a bare relative override (e.g. the "join.php" shown in
    // samples/listing/rules.php) against the gate's own current directory -
    // pure path arithmetic, no host/domain involved, so this never needs
    // $_SERVER['HTTP_HOST'] at all. An earlier version of this file resolved
    // the override to a full scheme://host/... URL using the Host header,
    // reasoning that RulesPublicController::agree()'s isValidReturnUrl()
    // would reject anything not matching a "real" host and fall back safely
    // — that reasoning was wrong: isValidReturnUrl() only checks for *a*
    // non-empty host, not a *legitimate* one (it has to stay that permissive
    // for its other job of validating a listing's own external URL, which
    // can legitimately be any domain), so a spoofed Host header passed
    // straight through. Staying relative here removes the host from the
    // picture entirely — isValidReturnUrl() now also accepts a root-relative
    // path directly (see that method), and the browser resolves the final
    // Location: header against whatever origin it's actually on, exactly
    // like every other embed in this codebase.
    //
    // Deliberately NOT using PHP's dirname() here: it's a filesystem
    // function that normalizes to DIRECTORY_SEPARATOR, and on Windows
    // dirname('/rules.php') returns '\' (not '/' or ''), which would corrupt
    // a root-level page's redirect into "\join.php". This does the same
    // "directory of a URL path" trim using only '/', so it behaves the same
    // on every OS Luster runs on.
    $_lusterCurrentPath = (string) (parse_url($_lusterSelfUrl, PHP_URL_PATH) ?: '/');
    $_lusterLastSlash   = strrpos($_lusterCurrentPath, '/');
    $_lusterCurrentDir  = $_lusterLastSlash === false ? '' : substr($_lusterCurrentPath, 0, $_lusterLastSlash);
    $_lusterRedirectTo  = $_lusterCurrentDir . '/' . $_lusterRedirectTo;
}
// else: already absolute, protocol-relative, or root-relative - used as-is.
$_lusterApp->getSession()->set('lstr_embed_return_to', $_lusterRedirectTo);
$_lusterMarker = 'rules_gate:' . $_lusterListingId;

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
    $response   = (new \Luster\Addons\Rules\Controllers\RulesPublicController($_lusterApp))
        ->agree(new \Luster\Core\Request(), ['id' => $_lusterListingId]);
    $_lusterUrl = $response->getRedirectUrl() ?? $_lusterRedirectTo;
    if (!headers_sent()) { header('Location: ' . $_lusterUrl, true, 302); exit; }
    echo '<script>window.location.replace(' . json_encode($_lusterUrl) . ');</script>';
    return;
}

// ---------------------------------------------------------------------------
// 4. Load the rule set — silently returns '' when not needed.
//    Wrapped in try/catch so a missing table after uninstall never breaks the
//    host page; failing open is safe (fan proceeds directly to join form).
// ---------------------------------------------------------------------------

try {
    $_lusterRulesRepo = new RulesRepo($_lusterApp->getDatabase());
    $_lusterRuleSet   = $_lusterRulesRepo->getForListing($_lusterListingId);
} catch (\Throwable) {
    $_lusterRuleSet = null;
}

if ($_lusterRuleSet === null || !$_lusterRuleSet->enabled || trim($_lusterRuleSet->body) === '') {
    // No active per-listing rules — try global fallback
    try {
        $_lusterSiteRepo    = new \Luster\Repositories\SiteSettingsRepo($_lusterApp->getDatabase());
        $_lusterGlobalBody    = trim((string) ($_lusterSiteRepo->get('rules_global_body') ?? ''));
        $_lusterGlobalEnabled = ($_lusterSiteRepo->get('rules_global_gate_enabled') ?? '0') === '1';
        if ($_lusterGlobalBody !== '' && $_lusterGlobalEnabled) {
            $_lusterGlobalVer = (int) ($_lusterSiteRepo->get('rules_global_version') ?? 1);
            $_lusterRuleSet   = new RuleSet(
                id:           0,
                fanlistingId: $_lusterListingId,
                body:         $_lusterGlobalBody,
                enabled:      true,
                version:      $_lusterGlobalVer,
                updatedAt:    '',
                gateType:     $_lusterSiteRepo->get('rules_global_gate_type')  ?? 'checkbox',
                gateLabel:    $_lusterSiteRepo->get('rules_global_gate_label') ?? '',
            );
        }
    } catch (\Throwable) {
        // Site settings unavailable — proceed without global rules
    }
}

if ($_lusterRuleSet === null || !$_lusterRuleSet->enabled || trim($_lusterRuleSet->body) === '') {
    // No active rules for this listing — proceed to join form
    if ($luster_return ?? false) {
        return '';
    }
    return; // echo nothing
}

// ---------------------------------------------------------------------------
// 5. Check session agreement
// ---------------------------------------------------------------------------

$_lusterSession  = $_lusterApp->getSession();
$_lusterStoredFp = (string) $_lusterSession->get('lstr_rules_agreed_' . $_lusterListingId, '');

if ($_lusterStoredFp === $_lusterRuleSet->fingerprint()) {
    // Already agreed to the current version — let join form through
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

// ---------------------------------------------------------------------------
// 6. Render the gate fragment
// ---------------------------------------------------------------------------

$_lusterBaseUrl    = rtrim((string) $_lusterApp->getConfig()->get('embed_base_url', ''), '/')
                   ?: $_lusterApp->getBaseUrl();
$_lusterFormAction = $_lusterSelfUrl;

try {
    $_lusterListing = (new \Luster\Repositories\ListingRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig()))
        ->getById($_lusterListingId);
} catch (\Throwable) {
    $_lusterListing = null;
}

// Build gate tokens based on gate type
$_lusterEscGateLabel = htmlspecialchars(
    $_lusterRuleSet->effectiveGateLabel(),
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
if ($_lusterRuleSet->gateType === 'button') {
    $_lusterGateCheckboxHtml = '';
    $_lusterGateButtonHtml   = '<button type="submit" class="fl-submit fl-rules-gate-btn" name="agree" value="1">'
                             . $_lusterEscGateLabel . '</button>';
} else {
    $_lusterGateCheckboxHtml = '<input type="checkbox" class="fl-rules-agree-check" name="agree" value="1" required>';
    $_lusterGateButtonHtml   = '<button type="submit" class="fl-submit fl-rules-gate-btn">'
                             . $_lusterEscGateLabel . '</button>';
}

$_lusterSettingsRepo = new \Luster\Repositories\ListingSettingsRepo($_lusterApp->getDatabase());
$_lusterEmbedSettings = $_lusterSettingsRepo->getResolvedEmbedSettings($_lusterListingId);
$_lusterGlobalDefaults = $_lusterSettingsRepo->getGlobalFormUrlDefaults();
$_lusterListingUrl = $_lusterListing?->url ?? '';

$_lusterResolveUrl = static function (string $settingKey) use ($_lusterEmbedSettings, $_lusterGlobalDefaults, $_lusterListingUrl): string {
    return \Luster\Support\ListingFormUrlResolver::resolve(
        (string) ($_lusterEmbedSettings[$settingKey] ?? ''),
        $_lusterListingUrl,
        (string) ($_lusterGlobalDefaults[$settingKey] ?? ''),
    );
};

$_lusterRulesBodyHtml = \Luster\Support\RulesBodyRenderer::render(
    $_lusterRuleSet->body,
    [
        'subject'       => $_lusterListing?->subject ?? '',
        'listing_title' => $_lusterListing?->title ?? '',
        'listing_type'  => $_lusterSettingsRepo->getListingType($_lusterListingId),
        'listing_url'   => $_lusterListingUrl,
        'join_url'      => $_lusterResolveUrl('form_url_join'),
        'update_url'    => $_lusterResolveUrl('form_url_update'),
    ],
    [
        'gate_checkbox' => $_lusterGateCheckboxHtml,
        'gate_button'   => $_lusterGateButtonHtml,
    ]
);

if (!\Luster\Support\RulesBodyRenderer::hasGateToken($_lusterRuleSet->body)) {
    $_lusterRulesBodyHtml .= "\n" . $_lusterGateCheckboxHtml . "\n" . $_lusterGateButtonHtml;
}

$_lusterHtml = $_lusterApp->getView()->renderFragment('addons/rules/gate.php', [
    'rules'           => $_lusterRuleSet,
    'already_agreed'  => false,
    'form_action'     => $_lusterFormAction,
    'return_to'       => $_lusterRedirectTo,
    'csrf_token'      => $_lusterApp->getCSRF()->token(),
    'rules_body_html' => $_lusterRulesBodyHtml,
    'form_marker'     => $_lusterMarker,
]);


// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}
echo $_lusterHtml;
