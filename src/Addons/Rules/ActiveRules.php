<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The one place that decides which Join Rules a fan gets on a listing: the
 listing's own rules, the global rules, or none. The rules gate, the agree step,
 the join form's agreement check and Edit Listing's Code Snippets row all ask
 here, so they can't disagree about it.
*/

declare(strict_types=1);

namespace Luster\Addons\Rules;

use Luster\Core\Application;
use Luster\Repositories\SiteSettingsRepo;

/**
 * Which rules apply, in this order:
 *
 *  1. The Rules add-on is switched off: none.
 *  2. The listing's own rules, when they're enabled and the text isn't blank.
 *  3. The global rules (Join Rules → Global Rules Template), when Gate Enabled is
 *     ticked there and the global text isn't blank.
 *  4. Otherwise none.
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
     * The rules this listing's fans get, or null when there are none. Global rules
     * come back as a RuleSet with id 0, so their fingerprint is "0:{version}".
     */
    public function forListing(int $listingId): ?RuleSet
    {
        if (!$this->addonOn || $listingId <= 0) {
            return null;
        }

        try {
            $own = $this->rules->getForListing($listingId);
        } catch (\Throwable) {
            $own = null;
        }
        if ($own !== null && $own->enabled && trim($own->body) !== '') {
            return $own;
        }

        return $this->globalRules($listingId);
    }

    /** The global rules, when Gate Enabled is ticked and the text isn't blank. */
    private function globalRules(int $listingId): ?RuleSet
    {
        try {
            $body = trim((string) ($this->settings->get('rules_global_body') ?? ''));
            if ($body === '' || $this->settings->get('rules_global_gate_enabled') !== '1') {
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
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
