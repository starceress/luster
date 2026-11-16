<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Immutable result of translating one Fanatically template entry.
 *
 * importable is true only when all of the following hold:
 *  - unmappedTokens is empty
 *  - containsPhp is false
 *  - unsupportedStructure is false
 *  - targetTemplateKey is not null
 *  - manualOnlyReason is null
 *  - translatedContent is within the TEXT byte limit
 *
 * preview_only entries may be viewed and downloaded but must never be written
 * to any Luster template storage.
 *
 * manualOnlyReason explains what to copy over by hand when a template can't be
 * imported automatically even though it has a Luster counterpart: it works too
 * differently (Fanatically's lost-password email), or the translation lacks
 * something its destination needs (a form, a list block, a set-password link;
 * see TemplateContracts::missing()). Such entries are always preview_only.
 *
 * commentsRemoved says the translation dropped comments Fanatically never showed,
 * and leftOut names the parts Luster can't show that were taken out (an FFF
 * badge...), so the preview can say so before the owner ticks it. takenOut holds
 * the owner's own words that came out because Luster shows that part its own way
 * (a form's success message), each with what it was for, and notes says anything
 * else the owner should know before ticking it (that a form template only covers
 * a page's first step). added holds what Luster put in that the owner didn't
 * write (the set-password sentence in an approval email), word for word, for the
 * preview to show. translatedContent is the translation, except for a file
 * refused before it was translated (PHP, a structure Luster can't take, a block
 * Luster draws itself that's there twice or inside a tag, or one too big once
 * translated), where it's the original, since building the translation could be
 * far bigger than the file. The preview's download gives the owner's original
 * whenever the file can't come over.
 */
final class TranslationResult
{
    public function __construct(
        public readonly string  $translatedContent,
        /** @var list<string> */
        public readonly array   $unmappedTokens,
        public readonly bool    $containsPhp,
        public readonly bool    $unsupportedStructure,
        public readonly ?string $targetTemplateKey,
        public readonly bool    $importable,
        public readonly ?string $manualOnlyReason = null,
        public readonly bool    $commentsRemoved = false,
        /** @var list<string> */
        public readonly array   $leftOut = [],
        /** @var list<array{label: string, text: string}> */
        public readonly array   $takenOut = [],
        /** @var list<string> */
        public readonly array   $notes = [],
        /** @var list<string> */
        public readonly array   $added = [],
    ) {}
}
