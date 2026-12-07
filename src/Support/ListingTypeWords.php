<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The words for a listing's type: the label the admin pages show ("Fanlisting",
 "Clique"...) and the lowercase word fans read in page titles and emails
 ("fanlisting", "clique"..., "listing" for Other).
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * A listing's type is stored as a key: 'listing' (a fanlisting), 'clique',
 * 'collective', 'shrine', 'webring' or 'other'. Edit Listing saves it in
 * lstr_fanlisting_settings.listing_type; the registry has its own free-text
 * listingtype column, which can hold anything ('fanlisting' on old installs).
 *
 * resolve() picks the key the way every fan-facing word does: what Edit Listing
 * saved wins; with nothing saved, the registry's text; with neither, 'listing'.
 *
 * publicWord() takes a key, never a word: 'listing' gives "fanlisting", so passing
 * it a word that came out of publicWord() would turn "listing" into "fanlisting".
 */
final class ListingTypeWords
{
    /** The admin label for each key, as the Add/Edit Listing type list shows it. */
    public const ADMIN_LABELS = [
        'listing'    => 'Fanlisting',
        'clique'     => 'Clique',
        'collective' => 'Collective',
        'shrine'     => 'Shrine',
        'webring'    => 'Webring',
        'other'      => 'Other',
    ];

    /** The word fans read for each key. Other gets plain "listing". */
    private const PUBLIC_WORDS = [
        'listing'    => 'fanlisting',
        'clique'     => 'clique',
        'collective' => 'collective',
        'shrine'     => 'shrine',
        'webring'    => 'webring',
        'other'      => 'listing',
    ];

    /** The admin label: "Fanlisting", "Clique"..., an unknown key capitalised as it is. */
    public static function adminLabel(string $type): string
    {
        return self::ADMIN_LABELS[$type] ?? ucfirst($type);
    }

    /**
     * The word fans read: "fanlisting", "clique", "collective", "shrine",
     * "webring", or "listing" for Other and anything unknown. A blank key is a
     * listing with no type saved, so it's "fanlisting", like 'listing'.
     */
    public static function publicWord(string $type): string
    {
        return self::PUBLIC_WORDS[self::fromText($type) ?? 'listing'];
    }

    /**
     * Stored text as a key: trimmed and lowercased, "fanlisting" or "listing" is
     * 'listing', a known type is itself, anything else is 'other' (so its word is
     * "listing", never "fanlisting"). Blank text is null: nothing is stored. Used
     * for the registry's free-text column and for Edit Listing's saved value alike.
     */
    public static function fromText(string $text): ?string
    {
        $text = strtolower(trim($text));
        if ($text === '') {
            return null;
        }
        if ($text === 'fanlisting') {
            return 'listing';
        }

        return isset(self::PUBLIC_WORDS[$text]) ? $text : 'other';
    }

    /**
     * The key for a listing: Edit Listing's saved type when there is one (null or
     * blank means nothing saved), otherwise the registry's, otherwise 'listing'.
     */
    public static function resolve(?string $saved, string $registry): string
    {
        return self::fromText($saved ?? '') ?? self::fromText($registry) ?? 'listing';
    }
}
