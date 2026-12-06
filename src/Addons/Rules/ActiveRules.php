<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The one place that decides which Join Rules a fan gets on a listing (the
 listing's own rules, the global rules, or none) and whether they have to agree
 to them before joining. The rules gate, the agree step, the join form's
 agreement check and Edit Listing's Code Snippets row all ask here, so they can't
 disagree about it.
*/

declare(strict_types=1);

namespace Luster\Addons\Rules;

use Luster\Core\Application;
use Luster\Repositories\SiteSettingsRepo;

/**
 * Which rules apply (Join Rules plan, docs/archive/PLAN_join-rules-2026-11-30.md):
 *
 *  1. The Rules add-on is switched off, or the every-listing switch (rules_mode) says
 *     "No listing has rules" (off): none. Nothing saved changes, so switching back
 *     restores everything.
 *  2. The listing's row is on (enabled):
 *     - Use the global rules (use_global): the global rules, when their text isn't blank.
 *     - Custom rules with text: the listing's own rules.
 *     - Custom rules with blank text count as Off (what bulk Enable can leave).
 *  3. Off (or no row): the global rules while the switch says "Every listing has rules"
 *     (every_listing), none while it says "Choose per listing" (per_listing).
 *
 * forListing() is what rules a listing has (a Rules page shows them); toAgreeTo() is
 * the same rules, but only when they ask fans to agree before joining (the gate and the
 * join form). Custom rules ask while their ask_agreement is on; the global rules while
 * rules_global_ask_agreement isn't '0'.
 *
 * This only decides what fans get. The admin editors and saving (RulesRepo), the
 * Listing Admin importer and the listing delete clean-up (their own SQL) read and
 * write lstr_rules directly, so rules that are saved but not in use are never hidden
 * from the owner.
 *
 * Never throws. A table or setting that can't be read counts as not being there, so
 * a missing lstr_rules table (or anything else going wrong here) can never stop a fan
 * from joining. The global rules don't live in lstr_rules, so they still apply when
 * only that table can't be read.
 */
final class ActiveRules
{
    public const MODE_PER_LISTING   = 'per_listing';
    public const MODE_EVERY_LISTING = 'every_listing';
    public const MODE_OFF           = 'off';

    public function __construct(
        private readonly RulesRepo $rules,
        private readonly SiteSettingsRepo $settings,
        private readonly bool $addonOn,
    ) {}

    public static function for(Application $app): self
    {
        $db = $app->getDatabase();

        return new self(new RulesRepo($db), new SiteSettingsRepo($db), $app->isAddonInstalled('Rules'));
    }

    /**
     * The every-listing switch. Migration 119 writes rules_mode from the old Gate Enabled
     * checkbox, so until it has run (code updated, migration not run yet) Gate Enabled
     * still decides, the way it did: ticked meant the global rules on every listing
     * without rules of its own. A fresh install has neither, which is per_listing.
     */
    public static function modeFrom(SiteSettingsRepo $settings): string
    {
        try {
            $mode = $settings->get('rules_mode');
            if (in_array($mode, [self::MODE_PER_LISTING, self::MODE_EVERY_LISTING, self::MODE_OFF], true)) {
                return $mode;
            }

            return $settings->get('rules_global_gate_enabled') === '1' ? self::MODE_EVERY_LISTING : self::MODE_PER_LISTING;
        } catch (\Throwable) {
            return self::MODE_PER_LISTING;
        }
    }

    /**
     * The rules this listing's fans get, or null when there are none. Global rules
     * come back as a RuleSet with id 0, so their fingerprint is "0:{version}".
     */
    public function forListing(int $listingId): ?RuleSet
    {
        if (!$this->addonOn || $listingId <= 0) {
            return null;
        }

        $mode = self::modeFrom($this->settings);
        if ($mode === self::MODE_OFF) {
            return null;
        }

        try {
            $own = $this->rules->getForListing($listingId);
        } catch (\Throwable) {
            $own = null;
        }

        return self::pick($own, $mode, $this->globalRules($listingId));
    }

    /**
     * The rule itself, from what's saved: the listing's own row ($own, null for no row),
     * the every-listing switch ($mode) and the global rules ($global, null when their text
     * is blank). forListing() uses it, and so does the Join Rules page for every row it
     * shows, so the page's Status column says exactly what fans get.
     */
    public static function pick(?RuleSet $own, string $mode, ?RuleSet $global): ?RuleSet
    {
        if ($mode === self::MODE_OFF) {
            return null;
        }

        if ($own !== null && $own->enabled) {
            if ($own->useGlobal) {
                return $global;
            }
            if (trim($own->body) !== '') {
                return $own;
            }
            // Custom with blank text counts as Off, below.
        }

        return $mode === self::MODE_EVERY_LISTING ? $global : null;
    }

    /**
     * The rules a fan has to agree to before joining this listing: forListing()'s,
     * when they ask for agreement. Null when there are none, or they don't ask.
     */
    public function toAgreeTo(int $listingId): ?RuleSet
    {
        $rules = $this->forListing($listingId);

        return $rules !== null && $rules->askAgreement ? $rules : null;
    }

    /**
     * The global rules as listing $listingId's fans would get them, when their text
     * isn't blank (whether any listing uses them is pick()'s question).
     */
    public function globalRules(int $listingId): ?RuleSet
    {
        try {
            $body = trim((string) ($this->settings->get('rules_global_body') ?? ''));
            if ($body === '') {
                return null;
            }

            return new RuleSet(
                id:           0,
                fanlistingId: $listingId,
                body:         $body,
                enabled:      true,
                version:      (int) ($this->settings->get('rules_global_version') ?? 1),
                updatedAt:    '',
                gateType:     (string) ($this->settings->get('rules_global_gate_type') ?? 'checkbox'),
                gateLabel:    (string) ($this->settings->get('rules_global_gate_label') ?? ''),
                useGlobal:    true,
                askAgreement: $this->settings->get('rules_global_ask_agreement') !== '0',
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
