<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Gets a Fanatically page template ready to translate: takes out what Fanatically
 never showed (comments), leaves out what Luster can't show, and checks the
 conditions still open and close in order.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Three small steps the template translator runs on a page template before and
 * after swapping its tokens. Pure: reads nothing, writes nothing.
 *
 * - stripComments(): Fanatically removed every HTML comment from a page before
 *   showing it, and on some pages PHP comment blocks too, so neither was ever on
 *   the page. They're removed the same way, so a token mentioned in a comment
 *   (Fanatically's own files list every token in one) doesn't stop the import.
 * - leaveOut(): the bits of a page Luster can't show and that only ever added
 *   something (an FFF badge, a random joined fanlisting) are taken out and named,
 *   so the rest can come over. A condition goes as a whole block, its contents
 *   with it, and a value goes on its own, but only from the text: inside an HTML
 *   tag (an <img src>, an <a href>) or a script or style, taking either out
 *   would leave the tag broken, so the file can't come over and the token is
 *   named. A block around whole elements is fine: every tag in it goes with it.
 * - unbalancedCondition(): Luster draws each {if_x}...{/if_x} pair on its own,
 *   so one that's never closed, closed out of order, or inside itself would
 *   leave a stray tag on the page.
 */
final class FanaticallyPageCleanup
{
    /**
     * The pages whose Fanatically code also removes <?php /* ... *\/ ?> blocks.
     * The others only remove HTML comments.
     */
    private const PHP_COMMENT_TYPES = ['stats', 'owned_listings', 'owned_listings_past', 'joined_listings', 'rules'];

    /**
     * Removes what Fanatically removed from this page before showing it, with
     * Fanatically's own patterns, in its order: HTML comments first, then (on some
     * pages) PHP comment blocks.
     *
     * @return array{0: string, 1: bool} the text, and whether anything was removed
     */
    public static function stripComments(string $type, string $content): array
    {
        $stripped = preg_replace('/<!--(.*?)-->/s', '', $content);
        if (is_string($stripped) && in_array($type, self::PHP_COMMENT_TYPES, true)) {
            $stripped = preg_replace('/<\?php\s*\/\*.*?\*\/\s*\?>/s', '', $stripped);
        }
        // A pattern that fails leaves the text as it was. The comments then stay,
        // which is harmless: a token inside one stops the import, as before.
        if (!is_string($stripped)) {
            return [$content, false];
        }

        return [$stripped, $stripped !== $content];
    }

    /**
     * Takes out the conditions and values Luster can't show, and says what went.
     *
     * Each condition block is removed from {if_x} to the first {/if_x}, the way
     * Fanatically matched them. A tag left without its partner stays in the text,
     * so it's a token Luster doesn't know and the file can't come over.
     *
     * A condition is only removed when none of its tags sits inside markup. In
     * <img src="{if_x}...{/if_x}"> removing the block would leave src="", a
     * broken picture, so the condition stays and its tags are named instead,
     * the same as a value in a tag. The tags are checked rather than the blocks:
     * if both ends of a block are in the text, every HTML tag lies wholly inside
     * the block or wholly outside it, so none can be cut in half.
     *
     * @param array<string, string> $conditions condition name (no if_) => what it showed, in words
     * @param array<string, string> $values     value name => what it showed, in words
     * @return array{content: string, left_out: list<string>, in_tag: list<string>}
     *         in_tag: condition tags and values found inside an HTML tag, a script
     *         or a style, as tokens
     */
    public static function leaveOut(string $content, array $conditions, array $values): array
    {
        $leftOut = [];
        $inTag   = [];
        // Where the markup is. Worked out when first needed, and again after the
        // text changes, since removing a block moves everything after it.
        $spans = null;

        foreach ($conditions as $name => $label) {
            $tags = [];
            foreach (['{if_' . $name . '}', '{/if_' . $name . '}'] as $tag) {
                if (str_contains($content, $tag)) {
                    $tags[] = $tag;
                }
            }
            if ($tags === []) {
                continue;
            }

            $spans ??= self::markupSpans($content);
            $tagsInMarkup = [];
            foreach ($tags as $tag) {
                if (self::anyInSpans($content, $tag, $spans)) {
                    $tagsInMarkup[] = $tag;
                }
            }
            if ($tagsInMarkup !== []) {
                array_push($inTag, ...$tagsInMarkup);
                continue;
            }

            $pattern = '/\{if_' . preg_quote($name, '/') . '\}.*?\{\/if_' . preg_quote($name, '/') . '\}/s';
            $count   = 0;
            $result  = preg_replace($pattern, '', $content, -1, $count);
            if (is_string($result) && $count > 0) {
                $content   = $result;
                $leftOut[] = $label;
                $spans     = null;
            }
        }

        // Every value is checked against the same text, before any is taken out,
        // so taking one out can't change whether another sits in a tag.
        $remove = [];
        foreach ($values as $name => $label) {
            $token = '{' . $name . '}';
            if (!str_contains($content, $token)) {
                continue;
            }
            $spans ??= self::markupSpans($content);
            if (self::anyInSpans($content, $token, $spans)) {
                $inTag[] = $token;
                continue;
            }
            $remove[]  = $token;
            $leftOut[] = $label;
        }
        if ($remove !== []) {
            $content = str_replace($remove, '', $content);
        }

        return ['content' => $content, 'left_out' => array_values(array_unique($leftOut)), 'in_tag' => $inTag];
    }

    /**
     * The first condition in the text that doesn't open and close in order, as
     * its tag ({if_x} or {/if_x}), or null when they all do.
     */
    public static function unbalancedCondition(string $content): ?string
    {
        preg_match_all('/\{(\/?)if_(\w[\w-]*)\}/', $content, $tags, PREG_SET_ORDER);

        // $open is the blocks open right now, innermost last. $isOpen holds the
        // same names as keys, so checking one is a single lookup however many
        // are open; searching $open each time slows right down on a big file.
        $open   = [];
        $isOpen = [];
        foreach ($tags as [$tag, $slash, $name]) {
            if ($slash === '') {
                if (isset($isOpen[$name])) {
                    return $tag; // the same block inside itself
                }
                $open[]        = $name;
                $isOpen[$name] = true;
                continue;
            }
            if ($open === [] || end($open) !== $name) {
                return $tag; // closed without being open, or across another block
            }
            array_pop($open);
            unset($isOpen[$name]);
        }

        return $open === [] ? null : '{if_' . end($open) . '}';
    }

    /**
     * Where the text is markup rather than words: each HTML tag from < to its >
     * (a > inside quotes doesn't end it), and the whole of each script and style
     * element. An unfinished tag runs to the end of the text.
     *
     * @return list<array{0: int, 1: int}> start and end offsets, both inside the span
     */
    private static function markupSpans(string $content): array
    {
        $spans  = [];
        $length = strlen($content);
        $offset = 0;
        while (($start = strpos($content, '<', $offset)) !== false) {
            $next = $content[$start + 1] ?? '';
            // "a < b" in text isn't a tag.
            if (!ctype_alpha($next) && $next !== '/' && $next !== '!') {
                $offset = $start + 1;
                continue;
            }

            $end   = null;
            $quote = null;
            for ($i = $start + 1; $i < $length; $i++) {
                $char = $content[$i];
                if ($quote !== null) {
                    if ($char === $quote) {
                        $quote = null;
                    }
                    continue;
                }
                if ($char === '"' || $char === "'") {
                    $quote = $char;
                } elseif ($char === '>') {
                    $end = $i;
                    break;
                }
            }
            if ($end === null) {
                $spans[] = [$start, $length - 1];
                break;
            }

            // A script or style counts up to the end of its closing tag.
            if (preg_match('/^<(script|style)\b/i', substr($content, $start, 7), $m) === 1) {
                $close = stripos($content, '</' . $m[1], $end);
                $after = $close === false ? false : strpos($content, '>', $close);
                $end   = $after === false ? $length - 1 : $after;
            }

            $spans[] = [$start, $end];
            $offset  = $end + 1;
        }

        return $spans;
    }

    /**
     * Whether any copy of the token sits inside one of the spans.
     *
     * The spans come in order and never overlap, and the copies are found in
     * order too, so both are walked left to right together, once: a span that
     * ends before one copy ends before every later copy as well, so it's never
     * looked at again. Checking every span for every copy instead took minutes
     * on a big file full of tags and tokens.
     *
     * @param list<array{0: int, 1: int}> $spans
     */
    private static function anyInSpans(string $content, string $token, array $spans): bool
    {
        $spanCount = count($spans);
        $span      = 0;
        $offset    = 0;
        while ($span < $spanCount && ($at = strpos($content, $token, $offset)) !== false) {
            // Skip the spans that end before this copy.
            while ($span < $spanCount && $spans[$span][1] < $at) {
                $span++;
            }
            // This span ends at or after the copy. It's inside if the span started
            // before it; otherwise the copy is in the text before this span.
            if ($span < $spanCount && $at > $spans[$span][0]) {
                return true;
            }
            $offset = $at + 1;
        }

        return false;
    }
}
