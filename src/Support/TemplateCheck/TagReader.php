<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Reads one HTML tag's name and attributes the way browsers do.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * One HTML tag (a TemplateScan::$markup span), read the way browsers read it: its name,
 * and each attribute's value with its character references (&#97;, &#x61;, &amp;) turned
 * into the characters they stand for. An attribute written twice keeps its first value,
 * and one written without a value has the value "".
 *
 * written() puts a tag one way, so a pattern for a tag (Need::$orHtml) only has to know
 * that one.
 */
final class TagReader
{
    /** An opening or closing tag's start: '<', any '/', then its name, as TemplateScanner reads it. */
    private const START = '/^<(\/?)([A-Za-z][^\s\/>{]*)/';

    /**
     * One attribute, from just after the last: any spaces and '/', its name, then any
     * '=' and its value, quoted (to the closing quote, or the tag's end) or not (to a
     * space or '>'). Possessive, so a tag of any length is one pass.
     */
    private const ATTRIBUTE = '/\G[\s\/]*+([^\s\/>][^\s\/>=]*+)(?:\s*+=\s*+(?:"([^"]*+)"?|\'([^\']*+)\'?|([^\s>]*+)))?/';

    /**
     * The tag's name in lower case, whether it's a closing tag, and its attributes as
     * lower-case name => value; null for text that isn't a tag.
     *
     * @return array{0: string, 1: bool, 2: array<string, string>}|null
     */
    public static function read(string $tag): ?array
    {
        if (preg_match(self::START, $tag, $start) !== 1) {
            return null;
        }
        preg_match_all(self::ATTRIBUTE, $tag, $all, PREG_SET_ORDER, strlen($start[0]));
        $attributes = [];
        foreach ($all as $one) {
            $attributes[strtolower($one[1])] ??= self::decoded(($one[2] ?? '') . ($one[3] ?? '') . ($one[4] ?? ''));
        }
        return [strtolower($start[2]), $start[1] === '/', $attributes];
    }

    /**
     * The tag written one way: '<' and its name, then ' name="value"' for each
     * attribute in the order written (each once, its name in lower case, its value as
     * read()), then '>', with every &, ", < and > in a name or value written as &amp;,
     * &quot;, &lt; and &gt;. So a '"' only ever starts or ends a value, ' name="' is only
     * ever the name attribute, and '>' only ever ends the tag. A closing tag is '</', its
     * name and '>'. Null for text that isn't a tag.
     */
    public static function written(string $tag): ?string
    {
        $read = self::read($tag);
        return $read === null ? null : self::write($read);
    }

    /**
     * A tag read() has read, as written() puts it.
     *
     * @param array{0: string, 1: bool, 2: array<string, string>} $read
     */
    public static function write(array $read): string
    {
        [$name, $closing, $attributes] = $read;
        if ($closing) {
            return '</' . self::escaped($name) . '>';
        }
        $written = '<' . self::escaped($name);
        foreach ($attributes as $attribute => $value) {
            $written .= ' ' . self::escaped((string) $attribute) . '="' . self::escaped($value) . '"';
        }
        return $written . '>';
    }

    /** A name or value as written() puts it. */
    public static function escaped(string $text): string
    {
        return strtr($text, ['&' => '&amp;', '"' => '&quot;', '<' => '&lt;', '>' => '&gt;']);
    }

    /**
     * A value with each character reference turned into the character it stands for:
     * a number (with or without its ';'), or a name ending in ';' that HTML knows. A
     * number that isn't a character is U+FFFD, as browsers have it.
     */
    public static function decoded(string $value): string
    {
        if (!str_contains($value, '&')) {
            return $value;
        }
        return (string) preg_replace_callback(
            '/&(?:#[xX]([0-9A-Fa-f]++);?|#([0-9]++);?|([A-Za-z][A-Za-z0-9]*+;))/',
            static function (array $m): string {
                if (($m[3] ?? '') !== '') {
                    return html_entity_decode('&' . $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $hex    = $m[1] !== '';
                $digits = ltrim($hex ? $m[1] : $m[2], '0');
                $code   = strlen($digits) > 7 ? 0x110000 : ($digits === '' ? 0 : ($hex ? (int) hexdec($digits) : (int) $digits));
                if ($code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
                    return "\u{FFFD}";
                }
                return (string) mb_chr($code, 'UTF-8');
            },
            $value,
        );
    }
}
