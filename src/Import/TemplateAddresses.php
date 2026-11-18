<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The addresses an owner wrote into their Fanatically templates: images, links,
 forms and stylesheet backgrounds that may point into the old install. The
 template import lists them, so nothing breaks unnoticed when that install is
 taken down. Fanatically's own templates have none: every link in them is a token.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Finds the addresses in one file, and says what's risky about each.
 *
 * Only what a browser would really load or follow counts, read as a browser reads
 * it: the src, href, action, background, poster and srcset of a page (quoted either
 * way or not at all, entities decoded, a srcset one picture at a time); url(...) in
 * its style attributes and <style> blocks, and in style.css; and the http:// and
 * https:// links in an email. Comments are taken out first: HTML comments the way
 * Fanatically did before showing a page, and CSS comments outside quoted strings,
 * read with CSS's own escapes (a \' or \" doesn't end a string), as are the
 * addresses in url(...).
 * Left out: empty values, #anchors, mailto:, tel:, data: and javascript:, and a value
 * that's only a token the file's token map knows (FanaticallyTemplateTranslator::
 * knownTokens()), maybe with a ?query or #anchor after it: Luster fills those with
 * its own address. A known token with a path after it, and any token the map doesn't
 * know, are listed.
 *
 * Each kind is found in one pass over the text, a match at a time, and only the
 * first KEPT different addresses are kept, by where each first appears, so a 512 KB
 * file full of them stays quick and small. Each address's marks come from all of
 * it, before it's cut to CHARS for the page.
 */
final class TemplateAddresses
{
    /** Addresses kept per file. */
    public const KEPT = 20;

    /** Each one is cut to this many characters on the page. */
    public const CHARS = 160;

    // Each pattern only repeats single characters, never a group, so PCRE can't run
    // out of stack on a long value. url(...) isn't a pattern: its strings have
    // escapes, so it's read by hand (urls()).
    private const ATTRIBUTE = '~(?<![\w-])(src|href|action|background|poster|srcset)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>`=]+))~i';
    private const STYLE_ATTRIBUTE = '~(?<![\w-])style\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i';
    private const LINK = '~\bhttps?://[^\s<>"\'`]+~i';

    /**
     * The first KEPT different addresses in a file, in the order they first appear
     * in it, each cut to CHARS with its marks (marks()), and how many different
     * ones there were.
     *
     * @param string       $category    'display', 'email' or 'style' (ZipTemplateReader)
     * @param list<string> $knownTokens the tokens the file's token map knows
     * @param ?string      $installRoot the Fanatically folder, for the folder mark
     * @return array{0: list<array{address: string, folder: bool, relative: bool}>, 1: int}
     */
    public static function find(string $text, string $category, array $knownTokens, ?string $installRoot): array
    {
        $found = new class (array_fill_keys($knownTokens, true)) {
            /** @var array<array-key, int> every different address => where it first appears */
            public array $seen = [];
            /** @var array<array-key, int> the ones kept => where each first appears */
            public array $kept = [];
            /** How many the kind being found now has kept. */
            public int $inKind = 0;

            /** @param array<string, true> $known */
            public function __construct(public readonly array $known)
            {
            }

            /**
             * One address, where it is. Each kind meets its addresses in the file's
             * order and keeps its own first KEPT, and an address keeps where it
             * first appears, whichever kind met it first: so the file's first KEPT
             * are always among the kept.
             */
            public function add(string $value, int $offset): void
            {
                $value = trim($value);
                if (TemplateAddresses::skipped($value, $this->known)) {
                    return;
                }
                if (isset($this->seen[$value])) {
                    if ($offset >= $this->seen[$value]) {
                        return;
                    }
                    $this->seen[$value] = $offset;
                    if (isset($this->kept[$value])) {
                        $this->kept[$value] = $offset;
                        return;
                    }
                } else {
                    $this->seen[$value] = $offset;
                }
                if ($this->inKind < TemplateAddresses::KEPT) {
                    $this->kept[$value] = $offset;
                    $this->inKind++;
                }
            }
        };

        if ($category === 'email') {
            self::each(self::LINK, $text, static function (array $m) use ($found): void {
                $found->add(rtrim($m[0][0], '.,;:!?)]'), $m[0][1]); // a sentence's own punctuation
            });
        } elseif ($category === 'style') {
            self::urls(self::cssWithoutComments(self::cssLines($text)), 0, $found);
        } else {
            // As Fanatically showed it: its HTML comments were taken out first.
            $text = self::htmlWithoutComments($text);
            self::each(self::ATTRIBUTE, $text, static function (array $m) use ($found): void {
                [$value, $at] = self::value($m, 2);
                $value = self::decoded($value);
                if (strtolower($m[1][0]) !== 'srcset') {
                    $found->add($value, $at);
                    return;
                }
                foreach (self::srcset($value) as $offset => $address) {
                    $found->add($address, $at + $offset);
                }
            });
            $found->inKind = 0;
            self::each(self::STYLE_ATTRIBUTE, $text, static function (array $m) use ($found): void {
                [$value, $at] = self::value($m, 1);
                self::urls(self::cssWithoutComments(self::cssLines(self::decoded($value))), $at, $found);
            });
            $found->inKind = 0;
            foreach (self::styleBlocks($text) as $at => $css) {
                self::urls(self::cssWithoutComments(self::cssLines($css)), $at, $found);
            }
        }

        asort($found->kept);
        $list = [];
        foreach (array_slice($found->kept, 0, self::KEPT, true) as $address => $offset) {
            $address = (string) $address;
            $list[]  = ['address' => mb_strlen($address) > self::CHARS ? mb_substr($address, 0, self::CHARS - 3) . '...' : $address]
                + self::marks($address, $installRoot);
        }

        return [$list, count($found->seen)];
    }

    /**
     * What's risky about an address: whether one of its path parts is the
     * Fanatically folder's name (the last part of the install root, unknown when the
     * top of the ZIP is that folder, or there's none), and whether it's relative (no
     * scheme, no leading /, no token at the start), so it only works while the page
     * showing it stays where it is.
     *
     * @return array{folder: bool, relative: bool}
     */
    public static function marks(string $address, ?string $installRoot): array
    {
        $parts  = explode('/', str_replace('\\', '/', (string) $installRoot));
        $folder = $installRoot === null || $installRoot === '' ? '' : (string) end($parts);

        // The path: after scheme://host (or //host), before ?query and #anchor, with
        // each token as a break between parts.
        $path = (string) preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//[^/]*~i', '', $address);
        $path = (string) preg_replace('~[?#].*$~s', '', $path);
        $path = (string) preg_replace('~\{[^}]*\}~', '/', $path);
        $inFolder = false;
        if ($folder !== '') {
            foreach (explode('/', $path) as $part) {
                if (strcasecmp($part, $folder) === 0) {
                    $inFolder = true;
                    break;
                }
            }
        }

        return [
            'folder'   => $inFolder,
            'relative' => preg_match('~^[a-z][a-z0-9+.-]*:~i', $address) !== 1 && !str_starts_with($address, '/') && !str_starts_with($address, '{'),
        ];
    }

    /**
     * Whether a value isn't one to list: empty, an anchor, a mailto:, tel:, data: or
     * javascript: link, or only a token Luster knows (with maybe a ?query or #anchor).
     *
     * @param array<string, true> $known
     */
    public static function skipped(string $value, array $known): bool
    {
        if ($value === '' || $value[0] === '#' || preg_match('~^(?:mailto|tel|data|javascript):~i', $value) === 1) {
            return true;
        }

        return preg_match('~^(\{[A-Za-z0-9_]+\})(?:[?#].*)?$~s', $value, $m) === 1 && isset($known[$m[1]]);
    }

    /**
     * Each picture's address in a srcset, by where it starts in it, read the way the
     * HTML standard reads one: an address runs to the next space (so a data: address
     * keeps its commas), and what follows it, up to a comma outside brackets, is its
     * size.
     *
     * @return array<int, string>
     */
    private static function srcset(string $value): array
    {
        $addresses = [];
        $length    = strlen($value);
        $at        = 0;
        while ($at < $length) {
            $at += strspn($value, " \t\n\r\f,", $at);
            if ($at >= $length) {
                break;
            }
            $start   = $at;
            $address = substr($value, $at, strcspn($value, " \t\n\r\f", $at));
            $at     += strlen($address);
            if (str_ends_with($address, ',')) {
                $address = rtrim($address, ',');
            } else {
                for ($depth = 0; $at < $length; $at++) {
                    $c = $value[$at];
                    if ($c === '(') {
                        $depth++;
                    } elseif ($c === ')' && $depth > 0) {
                        $depth--;
                    } elseif ($c === ',' && $depth === 0) {
                        $at++;
                        break;
                    }
                }
            }
            if ($address !== '') {
                $addresses[$start] = $address;
            }
        }

        return $addresses;
    }

    /** An attribute's value as the browser reads it: its entities decoded. */
    private static function decoded(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Each match of a pattern, in order, one at a time, with its offsets. A pattern
     * PCRE can't finish throws: it's never taken for "no more", which would quietly
     * lose every address after it.
     */
    private static function each(string $pattern, string $text, callable $then): void
    {
        $at = 0;
        while ($at <= strlen($text)) {
            $found = preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $at);
            if ($found === false) {
                throw new \RuntimeException('Luster couldn\'t read a template\'s addresses (' . preg_last_error_msg() . ').');
            }
            if ($found === 0) {
                return;
            }
            $then($m);
            $at = $m[0][1] + max(1, strlen($m[0][0]));
        }
    }

    /**
     * A match's value: the first of its alternatives (quoted with ", with ', or not)
     * that matched, from group $first on, with where it starts.
     *
     * @param array<int, array{0: string, 1: int}> $m
     * @return array{0: string, 1: int}
     */
    private static function value(array $m, int $first): array
    {
        for ($g = $first; $g < $first + 3; $g++) {
            if (isset($m[$g]) && $m[$g][1] >= 0) {
                return [$m[$g][0], $m[$g][1]];
            }
        }

        return ['', $m[0][1]];
    }

    /**
     * The url(...) addresses in some CSS (its line breaks already \n), at $base in
     * the file, with their CSS escapes read. Read by hand, a step at a time, the way
     * CSS reads one: a quoted address runs to its closing quote (cssStringEnd()); an
     * unquoted one runs to a space or ")", a backslash escaping the next character.
     * Either is an address only when ")" follows it (after any spaces). One that
     * isn't closed, or has an unescaped quote or "(" in it, is a bad url, which a
     * browser loads nothing from.
     */
    private static function urls(string $css, int $base, object $found): void
    {
        $lower  = strtolower($css);
        $length = strlen($css);
        $at     = 0;
        while (($start = strpos($lower, 'url(', $at)) !== false) {
            $i  = $start + 4;
            $i += strspn($css, " \t\n", $i);
            $c  = $css[$i] ?? '';
            if ($c === '"' || $c === "'") {
                $end   = self::cssStringEnd($css, $i, $closed);
                $value = $closed ? substr($css, $i + 1, $end - $i - 2) : null;
            } else {
                $end   = $i;
                $value = '';
                while ($end < $length) {
                    $end += strcspn($css, ")\"'( \t\n\\", $end);
                    if (($css[$end] ?? '') !== '\\') {
                        break;
                    }
                    if (($css[$end + 1] ?? '') === "\n") {
                        $value = null; // a line can't continue in an unquoted url
                        break;
                    }
                    $end = self::cssEscapeEnd($css, $end);
                }
                $end   = min($end, $length);
                $value = $value === null ? null : substr($css, $i, $end - $i);
            }
            $after = $end + strspn($css, " \t\n", $end);
            if ($value !== null && ($css[$after] ?? '') === ')') {
                $found->add(self::cssUnescaped($value), $base + $i);
            }
            $at = max($end, $start + 4);
        }
    }

    /**
     * CSS's line breaks as CSS reads them: CRLF, a lone CR and a form feed are each
     * one \n, before anything else is read, so a backslash before any of them
     * continues the line.
     */
    private static function cssLines(string $css): string
    {
        return str_replace(["\r\n", "\r", "\f"], "\n", $css);
    }

    /**
     * A CSS value with its escapes read, as a browser reads them: a backslash and up
     * to six hex digits (and one space after) is that character, a backslash before
     * a line break is nothing, and a backslash before anything else is that thing.
     */
    private static function cssUnescaped(string $value): string
    {
        if (!str_contains($value, '\\')) {
            return $value;
        }

        return (string) preg_replace_callback('~\\\\(?:([0-9a-fA-F]{1,6})[ \t\n\r\f]?|(.))~s', static function (array $m): string {
            if (($m[1] ?? '') !== '') {
                $code = (int) hexdec($m[1]);
                return $code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF) ? "\u{FFFD}" : (string) mb_chr($code, 'UTF-8');
            }
            return $m[2] === "\n" ? '' : $m[2];
        }, $value);
    }

    /**
     * The text with each HTML comment taken out, as Fanatically took them out before
     * showing a page. One that's never closed hides the rest, as a browser does.
     * Found with strpos, so many unclosed ones can't take long.
     */
    private static function htmlWithoutComments(string $text): string
    {
        $out = '';
        $at  = 0;
        while (($start = strpos($text, '<!--', $at)) !== false) {
            $out .= substr($text, $at, $start - $at);
            $end  = strpos($text, '-->', $start + 4);
            if ($end === false) {
                return $out;
            }
            $at = $end + 3;
        }

        return $out . substr($text, $at);
    }

    /**
     * CSS with each comment blanked out (spaces, so nothing moves), but not inside a
     * quoted string, where /* is just text. One that's never closed blanks the rest.
     * A step at a time with strcspn and strpos, so it can't take long.
     */
    private static function cssWithoutComments(string $css): string
    {
        $out    = '';
        $at     = 0;
        $length = strlen($css);
        while ($at < $length) {
            $plain = strcspn($css, '/"\'', $at);
            $out  .= substr($css, $at, $plain);
            $at   += $plain;
            if ($at >= $length) {
                break;
            }
            $c = $css[$at];
            if ($c === '/' && ($css[$at + 1] ?? '') !== '*') {
                $out .= '/';
                $at++;
                continue;
            }
            if ($c === '/') {
                $end  = strpos($css, '*/', $at + 2);
                $stop = $end === false ? $length : $end + 2;
                $out .= str_repeat(' ', $stop - $at);
            } else {
                $stop = self::cssStringEnd($css, $at);
                $out .= substr($css, $at, $stop - $at);
            }
            $at = $stop;
        }

        return $out;
    }

    /**
     * Where a CSS string that opens at $at ends, just past its closing quote, read
     * as a browser reads it (its line breaks already \n, cssLines()): a backslash
     * escapes the next character, so \' and \" don't close it, \\ is one backslash,
     * and a backslash before a line break continues the line; a line break that
     * isn't escaped ends it unclosed, there. Never closed: the end of the CSS.
     * $closed says whether its own quote closed it. A step at a time with strcspn,
     * so it can't take long.
     */
    private static function cssStringEnd(string $css, int $at, ?bool &$closed = null): int
    {
        $quote  = $css[$at];
        $length = strlen($css);
        $i      = $at + 1;
        $closed = false;
        while ($i < $length) {
            $i += strcspn($css, $quote . "\\\n", $i);
            if ($i >= $length) {
                break;
            }
            if ($css[$i] === '\\') {
                $i = self::cssEscapeEnd($css, $i);
                continue;
            }
            $closed = $css[$i] === $quote;

            return $closed ? $i + 1 : $i;
        }

        return min($i, $length);
    }

    /**
     * Just past the escape whose backslash is at $at, as CSS reads one: up to six
     * hex digits and one space, tab or line break after them, or else the one
     * character after the backslash (a line break included, which continues a
     * string's line).
     */
    private static function cssEscapeEnd(string $css, int $at): int
    {
        $hex = strspn($css, '0123456789abcdefABCDEF', $at + 1, 6);
        if ($hex === 0) {
            return min($at + 2, strlen($css));
        }
        $end = $at + 1 + $hex;

        return $end + (in_array($css[$end] ?? '', [' ', "\t", "\n"], true) ? 1 : 0);
    }

    /**
     * Each <style> block's CSS, by where it starts. One that's never closed runs
     * to the end. Found with strpos, so many unclosed ones can't take long.
     *
     * @return array<int, string>
     */
    private static function styleBlocks(string $html): array
    {
        $blocks = [];
        $lower  = strtolower($html);
        $at     = 0;
        while (($start = strpos($lower, '<style', $at)) !== false) {
            $open = strpos($lower, '>', $start);
            if ($open === false) {
                break;
            }
            $end = strpos($lower, '</style', $open);
            $blocks[$open + 1] = substr($html, $open + 1, ($end === false ? strlen($html) : $end) - $open - 1);
            if ($end === false) {
                break;
            }
            $at = $end;
        }

        return $blocks;
    }
}
