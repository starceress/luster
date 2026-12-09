<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Reads a template the way Luster's renderers will: every {...} token with where it
 is, and the HTML tags the checker counts.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * Finds tokens and tags. Works on bytes, so it never fails on text that isn't valid
 * UTF-8; every offset it gives is at an ASCII character ('{' or '<').
 *
 * A token is a brace, an optional '/', a name of letters, digits, '_', ':', '.' or '-'
 * starting with a letter or '_' (at most 64 characters), and a closing brace. So
 * "{ color: red }" (spaces) and "{0}" aren't tokens. Block tags are told apart
 * exactly the way TemplateEngine matches them: lower-case "if_" or "each_" and a name.
 *
 * The HTML is read left to right the way a browser reads it: a tag runs to the first
 * '>' outside quotes, so "<!--", "<div>" or ">" inside a quoted attribute is just
 * that attribute's text; a comment runs to the first "-->" (or "--!>"), and "<!-->"
 * and "<!--->" are whole, empty comments; "<!" or "<?" followed by anything else,
 * and "</" followed by something other than a letter, hide everything up to the next
 * '>' (browsers read them as comments too). A <script> or <style> runs to its own
 * closing tag (</script, then a space, '/' or '>'), and so does a <textarea>, whose
 * inside is text in the box: its tokens are where the page shows them, but nothing in
 * it is a tag or a comment. Anything never closed runs to the end of the text, as it
 * would in a browser.
 *
 * Inside an HTML tag, a block tag is read as if it weren't there, the way the page
 * reads it once the renderer has taken it out: a tag's name ends at a '{', and a block
 * tag before, inside or after an attribute's name, or between its '=' and its value,
 * leaves the attribute as it is. So <li{if_x} class="on"{/if_x}> and
 * <input {if_c}checked{/if_c}> are read whole. The checker makes sure no block's
 * removal changes how a tag reads (see TemplateChecker).
 *
 * Comments and code are marked, not skipped: the renderers fill tokens everywhere, so
 * a block tag in a comment still pairs with one outside it. The checker decides what
 * each place means (see TemplateChecker).
 */
final class TemplateScanner
{
    /** Anything that reads as a token: an optional "/", then a name of up to 64 characters. EmailCheck reads emails with it too. */
    public const TOKEN = '/\{(\/?)([A-Za-z_][A-Za-z0-9_:.\-]{0,63})\}/';

    /** A block tag, at the offset it's matched from (a token's 64-character limit included). */
    public const BLOCK_TAG = '/\G\{\/?(?:if_[A-Za-z0-9_:.\-]{1,61}|each_[A-Za-z0-9_:.\-]{1,59})\}/';

    /** The tags counted for "left open": ones HTML never closes by itself. */
    private const COUNTED = ['div', 'ul', 'ol', 'table', 'section', 'span', 'a'];

    /** Elements whose inside runs to their own closing tag, and what it is. */
    private const TEXT_ELEMENTS = ['script' => ScannedToken::IN_CODE, 'style' => ScannedToken::IN_CODE, 'textarea' => ScannedToken::IN_TEXT];

    /** The length of the block tag at $pos, or 0 when there's none. */
    public static function blockTagLength(string $text, int $pos): int
    {
        if (($text[$pos] ?? '') !== '{') {
            return 0;
        }
        return preg_match(self::BLOCK_TAG, $text, $m, 0, $pos) === 1 ? strlen($m[0]) : 0;
    }

    /**
     * The tag names the scanner treats as more than a tag: the counted ones and the
     * ones whose inside runs to their own closing tag.
     *
     * @return list<string>
     */
    public static function knownNames(): array
    {
        return [...self::COUNTED, ...array_keys(self::TEXT_ELEMENTS)];
    }

    /**
     * The comments, code and text boxes (as TemplateScan::$regions has them) and every
     * tag's own markup (as [start, end]), each in order.
     *
     * @return array{0: list<array{0: int, 1: int, 2: string, 3: string}>, 1: list<array{0: int, 1: int}>}
     */
    public static function html(string $text): array
    {
        [$regions, $markup] = self::readHtml($text);
        return [$regions, $markup];
    }

    public static function scan(string $text): TemplateScan
    {
        [$regions, $markup, $tags] = self::readHtml($text);
        // Only used here to say where each token is.
        $where = new TemplateScan([], [], $regions, [], $markup);

        $tokens = [];
        if (preg_match_all(self::TOKEN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches as $m) {
                $offset   = $m[0][1];
                $tokens[] = self::token($m[0][0], $m[1][0] === '/', $m[2][0], $offset, $where->whereAt($offset), $where->markupAt($offset) !== null);
            }
        }

        // PHP inside a comment is just text, but "<?php" starts a comment of its own
        // in a browser, which doesn't make it any less PHP.
        $php = [];
        if (preg_match_all('/<\?(?:php|=)/i', $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$found, $offset]) {
                $region = $where->regionAt($offset);
                if ($region === null || $region[2] !== ScannedToken::IN_COMMENT || $region[0] === $offset) {
                    $php[] = [$offset, $found];
                }
            }
        }

        return new TemplateScan($tokens, $tags, $regions, $php, $markup);
    }

    private static function token(string $raw, bool $slash, string $name, int $offset, string $where, bool $inTag): ScannedToken
    {
        foreach ([ScannedToken::IF => 'if_', ScannedToken::EACH => 'each_'] as $block => $prefix) {
            if (str_starts_with($name, $prefix) && strlen($name) > strlen($prefix)) {
                return new ScannedToken(
                    $offset,
                    $raw,
                    $slash ? ScannedToken::CLOSE : ScannedToken::OPEN,
                    $block,
                    substr($name, strlen($prefix)),
                    $where,
                    $inTag,
                );
            }
        }

        return new ScannedToken($offset, $raw, ScannedToken::VALUE, null, ($slash ? '/' : '') . $name, $where, $inTag);
    }

    /**
     * One pass over the HTML: the comments, code and text boxes (as [start, end, kind,
     * what], in order, never overlapping; what is 'comment', 'script', 'style',
     * 'textarea' or 'attribute'), every tag's own markup (as [start, end]) and the
     * counted tags outside them.
     *
     * @return array{0: list<array{0: int, 1: int, 2: string, 3: string}>, 1: list<array{0: int, 1: int}>, 2: list<HtmlTag>}
     */
    private static function readHtml(string $text): array
    {
        $regions = [];
        $markup  = [];
        $tags    = [];
        $length  = strlen($text);
        $pos     = 0;
        while (($lt = strpos($text, '<', $pos)) !== false) {
            if (substr($text, $lt, 4) === '<!--') {
                $end       = self::commentEnd($text, $lt + 4);
                $regions[] = [$lt, $end, ScannedToken::IN_COMMENT, 'comment'];
                $pos       = $end;
                continue;
            }
            $next = substr($text, $lt + 1, 1);
            $then = substr($text, $lt + 2, 1);
            if ($next === '!' || $next === '?' || ($next === '/' && $then !== '' && $then !== '>' && !ctype_alpha($then))) {
                // "<!DOCTYPE>", "<?xml ...>", "</ 3>": a comment to the next '>'.
                $gt        = strpos($text, '>', $lt + 2);
                $end       = $gt === false ? $length : $gt + 1;
                $regions[] = [$lt, $end, ScannedToken::IN_COMMENT, 'comment'];
                $pos       = $end;
                continue;
            }
            if (preg_match('/\G<(\/?)([A-Za-z][^\s\/>{]*)/', $text, $m, 0, $lt) !== 1) {
                $pos = $lt + 1;
                continue;
            }
            $closing = $m[1] === '/';
            $name    = strtolower($m[2]);
            $end     = self::tagEnd($text, $lt + strlen($m[0]), $regions, !$closing);
            $markup[] = [$lt, $end];
            if (in_array($name, self::COUNTED, true)) {
                $tags[] = new HtmlTag($lt, substr($text, $lt, $end - $lt), $name, $closing);
            }
            $pos = $end;

            if (!$closing && isset(self::TEXT_ELEMENTS[$name]) && $end < $length) {
                $found = preg_match('/<\/' . $name . '(?=[\s\/>{]|$)/i', $text, $c, PREG_OFFSET_CAPTURE, $end) === 1;
                $stop  = $found ? $c[0][1] : $length;
                if ($stop > $end) {
                    $regions[] = [$end, $stop, self::TEXT_ELEMENTS[$name], $name];
                }
                $pos = $stop;
            }
        }

        return [$regions, $markup, $tags];
    }

    /** Just past the end of a comment whose "<!--" ends just before $from. */
    private static function commentEnd(string $text, int $from): int
    {
        if (substr($text, $from, 1) === '>') {
            return $from + 1;
        }
        if (substr($text, $from, 2) === '->') {
            return $from + 2;
        }
        $ends = [];
        foreach (['-->', '--!>'] as $marker) {
            $at = strpos($text, $marker, $from);
            if ($at !== false) {
                $ends[] = $at + strlen($marker);
            }
        }
        return $ends === [] ? strlen($text) : min($ends);
    }

    /**
     * Just past a tag's '>', reading its attributes so a '>' in quotes doesn't end it;
     * the end of the text when there's none. An opening tag's style="" value goes into
     * $regions as code. Block tags outside the values are skipped (see the class notes).
     *
     * @param list<array{0: int, 1: int, 2: string, 3: string}> $regions
     */
    private static function tagEnd(string $text, int $pos, array &$regions, bool $opening): int
    {
        $length = strlen($text);
        while ($pos < $length) {
            $pos = self::skipped($text, $pos, " \t\n\f/");
            if ($pos >= $length) {
                break;
            }
            if ($text[$pos] === '>') {
                return $pos + 1;
            }
            if ($text[$pos] === '=') {
                // A stray '=' where a name should be is a name of its own.
                $attribute = '=';
                $pos++;
            } else {
                [$attribute, $pos] = self::attributeName($text, $pos);
            }
            $pos = self::skipped($text, $pos, " \t\n\f");
            if ($pos >= $length || $text[$pos] !== '=') {
                continue;
            }
            $pos = self::skipped($text, $pos + 1, " \t\n\f");
            if ($pos >= $length) {
                break;
            }
            $quote = $text[$pos];
            if ($quote === '"' || $quote === "'") {
                $close      = strpos($text, $quote, $pos + 1);
                $valueStart = $pos + 1;
                $valueEnd   = $close === false ? $length : $close;
                $pos        = $close === false ? $length : $close + 1;
            } else {
                $valueStart = $pos;
                $valueEnd   = $pos + strcspn($text, " \t\n\f>", $pos);
                $pos        = $valueEnd;
            }
            if ($attribute === 'style' && $opening && $valueEnd > $valueStart) {
                $regions[] = [$valueStart, $valueEnd, ScannedToken::IN_CODE, 'attribute'];
            }
        }
        return $length;
    }

    /** Past any of $space's characters and any block tags from $pos on. */
    private static function skipped(string $text, int $pos, string $space): int
    {
        while (true) {
            $pos  += strspn($text, $space, $pos);
            $block = self::blockTagLength($text, $pos);
            if ($block === 0) {
                return $pos;
            }
            $pos += $block;
        }
    }

    /**
     * An attribute's name from $pos (lower case, without the block tags in it) and
     * where it ends: at a space, '/', '>' or '='.
     *
     * @return array{0: string, 1: int}
     */
    private static function attributeName(string $text, int $pos): array
    {
        $length = strlen($text);
        $name   = '';
        while ($pos < $length) {
            $run   = strcspn($text, " \t\n\f/>={", $pos);
            $name .= substr($text, $pos, $run);
            $pos  += $run;
            if ($pos >= $length || $text[$pos] !== '{') {
                break;
            }
            $block = self::blockTagLength($text, $pos);
            if ($block === 0) {
                $name .= '{';
                $pos++;
            } else {
                $pos += $block;
            }
        }
        return [strtolower($name), $pos];
    }
}
