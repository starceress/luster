<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Checks one template box the way fans get it: an empty box is checked as the
 template it hands on to, and what's new since the box was saved is marked.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * The Template Checker's way in for a page or form template box.
 *
 * The box's own text is checked when it has any. An empty one (as its page reads it:
 * TemplateSources::isEmpty()) is checked as what fans get instead: on a listing's
 * Templates tab, the Global template, then Luster's own; on Global Templates and
 * Collective Templates, Luster's own. Luster's own is only a template for some pages: the rest draw their own
 * layout, and the report says so and checks nothing. Join Rules hand on the way
 * ActiveRules decides, which the caller works out (CheckContext::globalFor('rules_body')).
 *
 * Findings in a template the box hands on to are marked with where they are
 * (Finding::from()). Findings the saved text didn't have are marked new: the saved text
 * is checked the same way, and a finding counts as new when the current text has it
 * more often than the saved one (Finding::signature(), so moving text doesn't count).
 */
final class TemplateCheck
{
    /**
     * What an empty box means, by scope and by what fans get instead
     * (TemplateSources::lastResort(); Join Rules have their own, in resolve()).
     */
    private const EMPTY_NOTES = [
        CheckContext::LISTING => [
            TemplateSources::BUILT_IN     => 'This box and the Global one are empty, so this listing uses Luster\'s built-in template. This checks that one.',
            TemplateSources::LAYOUT       => 'This box and the Global one are empty, so this listing\'s page uses Luster\'s own layout. There\'s no template to check.',
            TemplateSources::OWN_MESSAGES => 'This box and the Global one are empty, so this listing\'s forms show Luster\'s own messages. There\'s no template to check.',
        ],
        CheckContext::GLOBAL => [
            TemplateSources::BUILT_IN     => 'This box is empty, so listings without their own template use Luster\'s built-in one. This checks that one.',
            TemplateSources::LAYOUT       => 'This box is empty, so listings without their own template use Luster\'s own layout. There\'s no template to check.',
            TemplateSources::OWN_MESSAGES => 'This box is empty, so listings without their own messages show Luster\'s own. There\'s no template to check.',
        ],
        CheckContext::COLLECTIVE => [
            TemplateSources::BUILT_IN     => 'This box is empty, so the page uses Luster\'s built-in template. This checks that one.',
            TemplateSources::LAYOUT       => 'This box is empty, so the page uses Luster\'s own layout. There\'s no template to check.',
            TemplateSources::OWN_MESSAGES => 'This box is empty, so each form shows Luster\'s own message. There\'s no template to check.',
        ],
    ];

    private function __construct() {}

    /**
     * @param string      $key   the box's template key, as TemplateCatalog has it: a listing's own
     *                           key ('members_template') on its Templates tab, a Global one
     *                           ('listing_default_members_template'), a collective one, or 'rules_body'
     * @param string|null $saved the box's text as last saved; null when nothing was ever saved (an
     *                           empty box)
     * @throws \InvalidArgumentException for a key the catalog doesn't have, or one that isn't in the
     *                                   context's scope
     */
    public static function run(string $key, string $text, CheckContext $context, ?string $saved): CheckReport
    {
        $profile = TemplateCatalog::profile($key);
        if ($profile === null || !self::inScope($key, $context)) {
            throw new \InvalidArgumentException(sprintf('The template checker has no "%s" template in %s scope.', $key, $context->scope));
        }

        [$checked, $source, $note] = self::resolve($key, $text, $context);
        if ($checked === null) {
            return new CheckReport(null, $note, []);
        }
        [$findings] = self::findings($profile, $context, $checked, $source);

        // What the saved text has, checked the same way: only when it could differ.
        $savedText = $saved ?? '';
        if (TextPositions::normalise($savedText) !== TextPositions::normalise($text)) {
            [$savedChecked, $savedSource] = self::resolve($key, $savedText, $context);
            if ($savedChecked !== $checked || $savedSource !== $source) {
                $findings = self::markNew($findings, $savedChecked === null || $savedSource === null
                    ? []
                    : self::findings($profile, $context, $savedChecked, $savedSource)[1]);
            }
        }

        return new CheckReport($source, $note, $findings);
    }

    /** Whether the key is a box of the context's page: Templates tab, Global Templates or Collective Templates. */
    private static function inScope(string $key, CheckContext $context): bool
    {
        if ($key === 'rules_body') {
            return $context->scope !== CheckContext::COLLECTIVE;
        }
        return match ($context->scope) {
            CheckContext::LISTING => TemplateSources::isListingKey($key),
            CheckContext::GLOBAL  => TemplateSources::isGlobalKey($key),
            default               => !TemplateSources::isListingKey($key) && !TemplateSources::isGlobalKey($key),
        };
    }

    /**
     * The text fans get for this box, where it comes from, and the note for an empty box.
     *
     * @return array{0: ?string, 1: ?string, 2: string} [text or null, Finding::IN_* or null, note]
     */
    private static function resolve(string $key, string $text, CheckContext $context): array
    {
        if (!TemplateSources::isEmpty($key, $text)) {
            return [$text, Finding::IN_BOX, ''];
        }

        if ($key === 'rules_body') {
            $global = $context->scope === CheckContext::LISTING ? $context->globalFor('rules_body') : null;
            return match (true) {
                $global !== null                         => [$global, Finding::IN_GLOBAL, 'This box is empty, so this listing shows the Global Join Rules. This checks those.'],
                $context->scope === CheckContext::GLOBAL => [null, null, 'This box is empty, so no listing gets the Global Join Rules. There\'s nothing to check.'],
                default                                  => [null, null, 'This box is empty, so this listing shows no Join Rules. There\'s nothing to check.'],
            };
        }

        if ($context->scope === CheckContext::LISTING) {
            $global = $context->globalFor($key);
            if ($global !== null) {
                return [$global, Finding::IN_GLOBAL, 'This box is empty, so this listing uses the Global template. This checks that one.'];
            }
        }

        $note    = self::EMPTY_NOTES[$context->scope][TemplateSources::lastResort($key)];
        $builtIn = TemplateSources::builtIn($key);
        return $builtIn !== null ? [$builtIn, Finding::IN_BUILT_IN, $note] : [null, null, $note];
    }

    /**
     * Every finding for this text, as fans of this context get it, marked with where it
     * is, and how often each comes up in all (TemplateChecker::counts()).
     *
     * @return array{0: list<Finding>, 1: array<string, int>}
     */
    private static function findings(TemplateProfile $profile, CheckContext $context, string $text, string $source): array
    {
        $profile            = TemplateCatalog::inContext($profile, $context, $text);
        [$found, $counts]   = TemplateChecker::checkProfileCounted($profile, $text);
        $findings           = self::withHints($profile, $found);
        return [$source === Finding::IN_BOX
            ? $findings
            : array_map(static fn(Finding $finding): Finding => $finding->from($source), $findings), $counts];
    }

    /**
     * Each unknown token with no "Did you mean" gets one from elsewhere, when there is
     * one (TokenHints): an old script's name for a token this template fills, or the
     * template that fills it.
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private static function withHints(TemplateProfile $profile, array $findings): array
    {
        $known  = null;
        $target = TemplateSources::isGlobalKey($profile->key) ? substr($profile->key, strlen('listing_default_')) : $profile->key;
        $hints  = [];
        foreach ($findings as $i => $finding) {
            if ($finding->code !== 'unknown_token' || $finding->suggestion !== null) {
                continue;
            }
            $raw = $finding->seenText();
            if (!array_key_exists($raw, $hints)) {
                $known      ??= $profile->knownTokens();
                $hints[$raw] = TokenHints::oldName($raw, $target, $known) ?? TokenHints::otherTemplate($raw, $profile);
            }
            if ($hints[$raw] !== null) {
                $findings[$i] = $finding->withSuggestion($hints[$raw]);
            }
        }
        return $findings;
    }

    /**
     * $findings with each one the saved text doesn't have (as often) marked new: of the
     * findings with one signature, the first as many as the saved text had are not. The
     * counts are all the saved text's findings (TemplateChecker::counts()), and $findings
     * lists each signature's first ones, so one the saved text had past the
     * MAX_FINDINGS cut isn't new. EmailCheck marks with it too.
     *
     * @param list<Finding>      $findings
     * @param array<string, int> $had      the saved text's counts
     * @return list<Finding>
     */
    public static function markNew(array $findings, array $had): array
    {
        $marked = [];
        foreach ($findings as $finding) {
            $signature = $finding->signature();
            if (($had[$signature] ?? 0) > 0) {
                $had[$signature]--;
                $marked[] = $finding;
            } else {
                $marked[] = $finding->asNew();
            }
        }
        return $marked;
    }
}
