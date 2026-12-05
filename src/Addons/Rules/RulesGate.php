<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The rules gate, shared by the two embeds that draw it: rules-gate.php (the
 agreement step on its own) and join.php (which shows the gate in place of its
 form until the fan has agreed). Works out whether a fan still has rules to agree
 to, draws the gate, and remembers which listings' gates a page already has, so a
 page with both embeds shows one gate and a second listing still gets its own.
*/

declare(strict_types=1);

namespace Luster\Addons\Rules;

use Luster\Core\Application;
use Luster\Support\RulesBodyRenderer;

final class RulesGate
{
    /**
     * Listings whose gate this page already has, or whose agreement it already handled.
     * A PHP request starts with none, so it's one page's record.
     *
     * @var array<int, true>
     */
    private static array $onPage = [];

    /** What the gate's form posts as its marker: the same from either embed, so either can take it. */
    public static function marker(int $listingId): string
    {
        return 'rules_gate:' . $listingId;
    }

    /**
     * The rules this fan still has to agree to on this listing, or null: none that ask
     * (ActiveRules::toAgreeTo(), also null while the add-on is switched off), or this
     * session agreed to this version already.
     */
    public static function stillToAgree(Application $app, int $listingId): ?RuleSet
    {
        $ruleSet = ActiveRules::for($app)->toAgreeTo($listingId);
        if ($ruleSet === null) {
            return null;
        }
        $agreed = (string) $app->getSession()->get('lstr_rules_agreed_' . $listingId, '');

        return $agreed === $ruleSet->fingerprint() ? null : $ruleSet;
    }

    /**
     * Takes this listing's gate for the page: true the first time, false once the other
     * embed has drawn it (or handled its agreement), so that one draws no second gate.
     */
    public static function claim(int $listingId): bool
    {
        if (isset(self::$onPage[$listingId])) {
            return false;
        }
        self::$onPage[$listingId] = true;

        return true;
    }

    /**
     * The gate: the rules with their agreement checkbox or button, in a form posting to
     * $formAction with the gate's marker. $returnTo goes in its return_to field, which
     * RulesPublicController::agree() falls back to.
     */
    public static function html(Application $app, int $listingId, RuleSet $ruleSet, string $formAction, string $returnTo): string
    {
        $label = htmlspecialchars($ruleSet->effectiveGateLabel(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($ruleSet->gateType === 'button') {
            $checkbox = '';
            $button   = '<button type="submit" class="fl-submit fl-rules-gate-btn" name="agree" value="1">' . $label . '</button>';
        } else {
            $checkbox = '<input type="checkbox" class="fl-checkbox fl-rules-agree-check" name="agree" value="1" required>';
            $button   = '<button type="submit" class="fl-submit fl-rules-gate-btn">' . $label . '</button>';
        }

        // The listing tokens, filled the same way as on the Rules embed (RulesTokens).
        $body = RulesBodyRenderer::render(
            $ruleSet->body,
            RulesTokens::forListing($app, $listingId),
            ['gate_checkbox' => $checkbox, 'gate_button' => $button],
        );
        if (!RulesBodyRenderer::hasGateToken($ruleSet->body)) {
            $body .= "\n" . $checkbox . "\n" . $button;
        }

        return $app->getView()->renderFragment('addons/rules/gate.php', [
            'rules'           => $ruleSet,
            'already_agreed'  => false,
            'form_action'     => $formAction,
            'return_to'       => $returnTo,
            'csrf_token'      => $app->getCSRF()->token(),
            'rules_body_html' => $body,
            'form_marker'     => self::marker($listingId),
        ]);
    }
}
