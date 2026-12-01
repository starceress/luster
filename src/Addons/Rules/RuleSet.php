<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Immutable value object representing a per-listing rule set. Holds the
 rule body text, enabled state, gate type (checkbox or button), gate
 label, and a version number that increments whenever the body changes.
 The fingerprint() method produces a stable identity string used by the
 session to track whether a fan has agreed to the current version.
*/

declare(strict_types=1);

namespace Luster\Addons\Rules;

/**
 * Represents a per-listing rule set, or the global rules (id 0).
 *
 * A listing's row says one of three things (Join Rules plan, S1):
 *  - enabled false: Off;
 *  - enabled true, useGlobal true: use the global rules (its own text is kept, unused);
 *  - enabled true, useGlobal false: its own Custom rules (blank text counts as Off).
 * askAgreement says whether fans have to agree before joining (Custom rules only; the
 * global rules have their own setting, rules_global_ask_agreement). Both columns come
 * from Migration 119; before it they read as false and true, which is what every row
 * meant then.
 */
final class RuleSet
{
    public function __construct(
        public readonly int    $id,
        public readonly int    $fanlistingId,
        public readonly string $body,
        public readonly bool   $enabled,
        public readonly int    $version,
        public readonly string $updatedAt,
        public readonly string $gateType  = 'checkbox',
        public readonly string $gateLabel = '',
        public readonly bool   $useGlobal = false,
        public readonly bool   $askAgreement = true,
    ) {}

    /**
     * Stable identity string stored in the session to represent fan agreement.
     * Encodes both the row ID (so delete→recreate creates a new identity even at
     * the same version number) and the version (so body edits also invalidate).
     */
    public function fingerprint(): string
    {
        return $this->id . ':' . $this->version;
    }

    /**
     * The gate label to display, falling back to a type-appropriate default
     * when no custom label has been set.
     */
    public function effectiveGateLabel(): string
    {
        if ($this->gateLabel !== '') {
            return $this->gateLabel;
        }

        return $this->gateType === 'button'
            ? 'Proceed'
            : 'Proceed';
    }
}
