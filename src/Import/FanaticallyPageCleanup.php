<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Gets a Fanatically page template ready to translate: takes out what Fanatically
 never showed (comments), leaves out what Luster can't show or shows its own way,
 and checks the conditions still open and close in order.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Small steps the template translator runs on a page template before and after
 * swapping its tokens. Pure: reads nothing, writes nothing.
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
 * - takeOut() and unwrap(), for form pages: a block Luster shows its own way (a
 *   form's success message) is taken out whole, by the same rule, and handed
 *   back so the preview can show it; a block that's always showing where Luster
 *   uses the template ({if_form}) keeps its contents and loses its two tags.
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
     * Each condition's blocks go whole (removeBlocks()), unless one of its tags
     * sits inside markup: then the condition stays and its tags are named, the
     * same as a value in a tag. A tag left without its partner stays in the text,
     * so it's a token Luster doesn't know and the file can't come over.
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

        // One condition at a time, each checked against the text the earlier ones
        // left, since removing a block moves everything after it.
        foreach ($conditions as $name => $label) {
            $result  = self::removeBlocks($content, $name);
            $content = $result['content'];
            array_push($inTag, ...$result['in_tag']);
            if ($result['removed'] !== []) {
                $leftOut[] = $label;
            }
        }

        // Every value is checked against the same text, before any is taken out,
        // so taking one out can't change whether another sits in a tag.
        $remove = [];
        $spans  = null; // where the markup is, worked out when first needed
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
     * Takes out each named condition's blocks whole, like leaveOut(), and hands
     * back what was inside them. For a part Luster shows its own way, such as a
     * form page's success message: Luster only uses a form template while the
     * form is showing, so in Fanatically's terms that block is always off.
     *
     * The same rule as leaveOut(): a condition with a tag inside markup stays where
     * it is, and its tags are named.
     *
     * @param list<string> $names condition names (no if_), in the order Fanatically checked them
     * @return array{content: string, taken: array<string, list<string>>, in_tag: list<string>}
     *         taken: condition name => the text inside each of its blocks
     */
    public static function takeOut(string $content, array $names): array
    {
        $taken = [];
        $inTag = [];
        foreach ($names as $name) {
            $result  = self::removeBlocks($content, $name);
            $content = $result['content'];
            array_push($inTag, ...$result['in_tag']);
            if ($result['removed'] !== []) {
                $taken[$name] = $result['removed'];
            }
        }

        return ['content' => $content, 'taken' => $taken, 'in_tag' => $inTag];
    }

    /**
     * Keeps what's inside each {if_x}...{/if_x} block and drops its two tags, the
     * way Fanatically drew a condition that's on. For a condition that's always on
     * wherever Luster uses the template ({if_form} on a form page). Nothing is
     * removed, so a tag inside markup is no harm. A tag without its partner stays,
     * so it's a token Luster doesn't know and the file can't come over.
     */
    public static function unwrap(string $content, string $name): string
    {
        $pattern = '/\{if_' . preg_quote($name, '/') . '\}(.*?)\{\/if_' . preg_quote($name, '/') . '\}/s';
        $result  = preg_replace($pattern, '$1', $content);

        // A pattern that fails leaves the tags, which then stop the import.
        return is_string($result) ? $result : $content;
    }

    /**
     * Whether the token's first copy sits inside an {if_x}...{/if_x} block of this
     * condition, the blocks matched from {if_x} to the first {/if_x} as Fanatically
     * matched them. For a token that may only appear once, so its first copy is the
     * only one. Used to leave out a condition the page already has around it: the
     * same condition inside itself is refused (unbalancedCondition()).
     */
    public static function insideCondition(string $content, string $token, string $name): bool
    {
        $at = strpos($content, $token);
        if ($at === false) {
            return false;
        }
        $pattern = '/\{if_' . preg_quote($name, '/') . '\}.*?\{\/if_' . preg_quote($name, '/') . '\}/s';
        if (preg_match_all($pattern, $content, $blocks, PREG_OFFSET_CAPTURE) === false) {
            return false;
        }
        foreach ($blocks[0] as [$text, $start]) {
            if ($at > $start && $at < $start + strlen($text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replaces each copy of the token by what fits where it is: $inside for a copy
     * already inside an {if_x}...{/if_x} block of this condition (the blocks matched
     * as Fanatically matched them), $outside for any other. For a whole picture tag
     * that needs a condition around it unless the owner already put one there:
     * adding it again would be the same condition inside itself, which is refused.
     *
     * With $build false nothing is built: only the length the text would have,
     * worked out from the counts, so a size check can come first.
     *
     * @return array{content: string, length: int}
     */
    public static function replaceGuarded(string $content, string $token, string $name, string $inside, string $outside, bool $build = true): array
    {
        $pattern = '/\{if_' . preg_quote($name, '/') . '\}.*?\{\/if_' . preg_quote($name, '/') . '\}/s';
        $blocks  = preg_match_all($pattern, $content, $found, PREG_OFFSET_CAPTURE) === false ? [] : $found[0];

        // The copies and the blocks are both in order, so one pass over each.
        $out    = '';
        $from   = 0;
        $block  = 0;
        $length = strlen($content);
        $offset = 0;
        while (($at = strpos($content, $token, $offset)) !== false) {
            while ($block < count($blocks) && $blocks[$block][1] + strlen($blocks[$block][0]) <= $at) {
                $block++;
            }
            $guarded = $block < count($blocks) && $at > $blocks[$block][1];
            $with    = $guarded ? $inside : $outside;
            $length += strlen($with) - strlen($token);
            if ($build) {
                $out .= substr($content, $from, $at - $from) . $with;
            }
            $from   = $at + strlen($token);
            $offset = $from;
        }

        return ['content' => $build ? $out . substr($content, $from) : '', 'length' => $length];
    }

    /** Whether any copy of the token sits inside markup: an HTML tag, a script or a style. */
    public static function inMarkup(string $content, string $token): bool
    {
        return str_contains($content, $token) && self::anyInSpans($content, $token, self::markupSpans($content));
    }

    /**
     * Removes every {if_x}...{/if_x} block of one condition, from {if_x} to the
     * first {/if_x}, the way Fanatically matched them. If either tag sits inside
     * markup anywhere, nothing is removed and those tags are named: in
     * <img src="{if_x}...{/if_x}"> removing the block would leave src="", a broken
     * picture. The tags are checked rather than the blocks: if both ends of a
     * block are in the text, every HTML tag lies wholly inside the block or wholly
     * outside it, so none can be cut in half.
     *
     * @return array{content: string, removed: list<string>, in_tag: list<string>}
     *         removed: the text inside each block that was taken out
     */
    private static function removeBlocks(string $content, string $name): array
    {
        $unchanged = ['content' => $content, 'removed' => [], 'in_tag' => []];

        $tags = [];
        foreach (['{if_' . $name . '}', '{/if_' . $name . '}'] as $tag) {
            if (str_contains($content, $tag)) {
                $tags[] = $tag;
            }
        }
        if ($tags === []) {
            return $unchanged;
        }

        $spans = self::markupSpans($content);
        $inTag = [];
        foreach ($tags as $tag) {
            if (self::anyInSpans($content, $tag, $spans)) {
                $inTag[] = $tag;
            }
        }
        if ($inTag !== []) {
            return ['in_tag' => $inTag] + $unchanged;
        }

        // A pattern that fails removes nothing. The tags then stay, and stop the import.
        $pattern = '/\{if_' . preg_quote($name, '/') . '\}(.*?)\{\/if_' . preg_quote($name, '/') . '\}/s';
        if (preg_match_all($pattern, $content, $blocks) === false || $blocks[1] === []) {
            return $unchanged;
        }
        $result = preg_replace($pattern, '', $content);
        if (!is_string($result)) {
            return $unchanged;
        }

        return ['content' => $result, 'removed' => $blocks[1], 'in_tag' => []];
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
