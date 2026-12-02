<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable Join Rules, to read. Shows the rules this listing's fans get (its own
 custom rules or the global rules, as Join Rules decides), with no agreement form,
 so a page can show the rules whether or not a fan has already agreed. The rules
 gate (rules-gate.php) is where fans agree.

 Prints nothing while the listing has no rules, while Join Rules are off for every
 listing, or while the Rules add-on is switched off (Disable on the Add-ons page).
 Starts no session: there's no form.
*/

declare(strict_types=1);

use Luster\Addons\Rules\ActiveRules;
use Luster\Addons\Rules\RulesTokens;
use Luster\Support\RulesBodyRenderer;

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

// Switched off: exactly nothing, whatever rules are saved.
if (!$_lusterApp->isAddonInstalled('Rules')) {
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

// ---------------------------------------------------------------------------
// 3. The rules, decided as for the gate (ActiveRules), but whether or not they
//    ask fans to agree: this only shows them.
// ---------------------------------------------------------------------------

$_lusterRuleSet = ActiveRules::for($_lusterApp)->forListing($_lusterListingId);

if ($_lusterRuleSet === null) {
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

$_lusterHtml = $_lusterApp->getView()->renderFragment('addons/rules/rules.php', [
    'rules_body_html' => RulesBodyRenderer::renderDisplay(
        $_lusterRuleSet->body,
        RulesTokens::forListing($_lusterApp, $_lusterListingId),
    ),
]);

// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}
echo $_lusterHtml;
