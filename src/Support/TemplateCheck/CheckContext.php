<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Where a template is being checked from: one listing's Templates tab, Global Templates
 or Collective Templates, and what that place knows about the page.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Models\AdditionalField;

/**
 * What the check of one box needs to know that the template's profile can't: the
 * listing's own fields and whether its Join form asks for a country (both exact on a
 * listing's Templates tab, and different from listing to listing on Global Templates),
 * and the Global template a listing's empty box hands on to.
 *
 * Plain data, read by the caller (FieldRepo::getFieldsForListing(),
 * ListingSettingsRepo::getResolvedEmbedSettings() and the Global templates), so the
 * check itself never touches the database.
 */
final class CheckContext
{
    public const LISTING    = 'listing';
    public const GLOBAL     = 'global';
    public const COLLECTIVE = 'collective';

    /**
     * @param list<AdditionalField>|null $fields    the listing's own fields; null where they
     *                                              depend on the listing
     * @param array<string, string|null> $globals   by a listing's own key ('members_template'),
     *                                              the Global template its empty box hands on
     *                                              to; for 'rules_body', the Global Join Rules
     *                                              when the listing would show them, else null
     * @param list<AdditionalField>      $anyFields on Global Templates, every field any listing
     *                                              has (FieldRepo::getAllFields()'s lists, as
     *                                              one); empty elsewhere
     */
    private function __construct(
        public readonly string $scope,
        public readonly ?int $listingId,
        public readonly ?array $fields,
        /** Whether the listing's Join form asks for a country; null where it depends on the listing. */
        public readonly ?bool $countryOn,
        private readonly array $globals,
        public readonly array $anyFields = [],
    ) {}

    /**
     * One listing's Templates tab (and its Join Rules).
     *
     * @param list<AdditionalField>      $fields
     * @param array<string, string|null> $globals see the constructor
     */
    public static function forListing(int $listingId, array $fields, bool $countryOn, array $globals = []): self
    {
        return new self(self::LISTING, $listingId, array_values($fields), $countryOn, $globals);
    }

    /**
     * Global Templates (and the Global Join Rules): used by every listing without its own.
     *
     * @param list<AdditionalField> $anyFields every field any listing has (FieldRepo::getAllFields()'s lists, as one)
     */
    public static function forGlobal(array $anyFields = []): self
    {
        return new self(self::GLOBAL, null, null, null, [], array_values($anyFields));
    }

    /** Collective Templates. */
    public static function forCollective(): self
    {
        return new self(self::COLLECTIVE, null, null, null, []);
    }

    /** The Global template a listing's empty box hands on to, or null when there's none (or it's empty too). */
    public function globalFor(string $key): ?string
    {
        $text = $this->globals[$key] ?? null;
        return TemplateSources::isEmpty($key, $text) ? null : $text;
    }
}
