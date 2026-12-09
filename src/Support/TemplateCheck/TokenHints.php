<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Where else a token Luster doesn't fill here comes from: another script's name for
 one of this template's tokens, or another template or email that fills it.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Import\EnthusiastImportSource;
use Luster\Import\FanaticallyTemplateTranslator;

/**
 * Suggestions for a token that isn't close to any this template fills
 * (Suggestions::closest() found nothing): the names the importers translate
 * (FanaticallyTemplateTranslator's maps, EnthusiastImportSource::EMAIL_TOKENS), then
 * where Luster does fill it.
 */
final class TokenHints
{
    /** @var array<string, array{0: string, 1: list<string>}>|null each template's label and tokens, by key, worked out once */
    private static ?array $templateTokens = null;

    private function __construct() {}

    /**
     * "Did you mean {fan_name}?" for an old script's name for a token this template
     * fills: Fanatically's (its file for $target first, then any of its files) or, in
     * an email, Enthusiast's $$name$$.
     *
     * @param string       $target the template's key, or 'email:' and the email's type
     * @param list<string> $known  the tokens this template fills, as written
     */
    public static function oldName(string $raw, string $target, array $known): ?string
    {
        $maps = FanaticallyTemplateTranslator::tokenMaps();
        usort($maps, static fn(array $a, array $b): int => ($b['target'] === $target) <=> ($a['target'] === $target));
        if (str_starts_with($target, 'email:')) {
            $maps[] = ['target' => null, 'map' => EnthusiastImportSource::EMAIL_TOKENS];
        }
        foreach ($maps as $entry) {
            $luster = $entry['map'][$raw] ?? null;
            if (is_string($luster) && in_array($luster, $known, true)) {
                return "Did you mean {$luster}?";
            }
        }
        return null;
    }

    /**
     * Another template that fills this token: "{fan_name} is filled in the Members
     * List template, but not in this one." Null when none does.
     */
    public static function otherTemplate(string $raw, TemplateProfile $profile): ?string
    {
        if (self::$templateTokens === null) {
            self::$templateTokens = [];
            foreach (TemplateCatalog::keys() as $key) {
                $other = TemplateCatalog::profile($key);
                if ($other !== null) {
                    self::$templateTokens[$key] = [$other->label, $other->knownTokens()];
                }
            }
        }
        foreach (self::$templateTokens as [$label, $tokens]) {
            if ($label !== $profile->label && in_array($raw, $tokens, true)) {
                return sprintf('%s is filled in the %s template, but not in this one.', $raw, $label);
            }
        }
        return null;
    }
}
