<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Where a finding is, in the two ways PHP and the browser count: bytes for PHP,
 UTF-16 units for a textarea's selection.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * Line breaks and positions.
 *
 * A browser sends a textarea's line breaks as "\r\n" (FormData's multipart encoding
 * does that), while textarea.value has "\n". So the text is normalised first, and
 * every position is worked out on the normalised text.
 *
 * PHP counts bytes; setSelectionRange() counts UTF-16 units. In valid UTF-8, every
 * byte that isn't a continuation byte (0x80-0xBF) starts one character, which is one
 * UTF-16 unit, except a 4-byte character (lead byte 0xF0-0xF7, such as an emoji),
 * which is two. Counting those bytes gives the same number as converting the text to
 * UTF-16 and halving its length, without the copy.
 */
final class TextPositions
{
    /** How much of a long line the quote keeps on each side of the finding, in bytes. */
    private const QUOTE_CONTEXT = 30;

    /** How long a line can be and still be quoted whole, in bytes. */
    private const QUOTE_WHOLE_LINE = 90;

    /** The text with every "\r\n" and lone "\r" turned into "\n", as the textarea has it. */
    public static function normalise(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /** UTF-16 units in a piece of valid UTF-8. */
    public static function utf16Length(string $utf8): int
    {
        return strlen($utf8)
            - (int) preg_match_all('/[\x80-\xBF]/', $utf8)
            + (int) preg_match_all('/[\xF0-\xF7]/', $utf8);
    }

    /**
     * Lines, quotes and UTF-16 positions for a set of findings in one text, worked out
     * in one pass from the start of the text however many findings there are.
     *
     * @param list<Finding> $findings
     * @return list<Finding> in the same order
     */
    public static function place(string $text, array $findings, bool $validUtf8): array
    {
        $order = array_keys($findings);
        usort($order, static fn(int $a, int $b): int => ($findings[$a]->offset ?? -1) <=> ($findings[$b]->offset ?? -1));

        $placed    = $findings;
        $lastByte  = 0;
        $lastLine  = 1;
        $lastUnits = 0;
        foreach ($order as $i) {
            $finding = $findings[$i];
            if ($finding->offset === null) {
                continue;
            }
            $offset = max(0, min($finding->offset, strlen($text)));
            $piece  = substr($text, $lastByte, $offset - $lastByte);

            $lastLine  += substr_count($piece, "\n");
            $lastUnits += $validUtf8 ? self::utf16Length($piece) : 0;
            $lastByte   = $offset;

            $placed[$i] = $finding->placed(
                $lastLine,
                self::quote($text, $offset, $finding->length),
                $validUtf8 ? $lastUnits : null,
                $validUtf8 ? self::utf16Length(substr($text, $offset, $finding->length)) : null,
            );
        }

        return $placed;
    }

    /**
     * The line a finding is on, cut down around it when the line is long. Cut at
     * character boundaries (mb_strcut), with "..." where it was cut.
     */
    public static function quote(string $text, int $offset, int $length): string
    {
        $before    = strrpos(substr($text, 0, $offset), "\n");
        $lineStart = $before === false ? 0 : $before + 1;
        // A finding that runs over several lines (an HTML tag can) is quoted from its
        // own first line.
        $after     = strpos($text, "\n", $offset);
        $lineEnd   = $after === false ? strlen($text) : $after;

        if ($lineEnd - $lineStart <= self::QUOTE_WHOLE_LINE) {
            return trim(substr($text, $lineStart, $lineEnd - $lineStart));
        }

        $from  = max($lineStart, $offset - self::QUOTE_CONTEXT);
        $to    = min($lineEnd, $offset + min($length, self::QUOTE_WHOLE_LINE - 2 * self::QUOTE_CONTEXT) + self::QUOTE_CONTEXT);
        $quote = mb_strcut($text, $from, $to - $from, 'UTF-8');

        return ($from > $lineStart ? '...' : '') . trim($quote) . ($to < $lineEnd ? '...' : '');
    }
}
