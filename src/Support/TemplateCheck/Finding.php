<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One thing the Template Checker found in a template: how serious it is, what it
 says to the owner, and where it is in the box.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * A finding, ready to show.
 *
 * Positions are given twice. `offset` and `length` count bytes in the checked text
 * (after TextPositions::normalise()), which is what PHP works with. `start` and `span`
 * count UTF-16 units in the same text, which is what a textarea's setSelectionRange()
 * counts: they part after any character outside plain ASCII. Both are null when the
 * finding isn't about one spot (a missing part, say), and `start`/`span` are also null
 * when the template isn't valid UTF-8, since a browser couldn't have sent that text.
 */
final class Finding
{
    /** Fans will see something broken, or the form can't be sent. */
    public const PROBLEM = 'problem';
    /** Probably a mistake. */
    public const CHECK = 'check';
    /** Worth knowing. */
    public const TIP = 'tip';

    /** Found in the text in the box being checked. */
    public const IN_BOX = 'box';
    /** Found in the Global template an empty listing box hands on to. */
    public const IN_GLOBAL = 'global';
    /** Found in Luster's built-in template an empty box hands on to. */
    public const IN_BUILT_IN = 'built_in';

    /** Problems first, then Checks, then Tips. */
    public const LEVEL_ORDER = [self::PROBLEM => 0, self::CHECK => 1, self::TIP => 2];

    public function __construct(
        public readonly string $level,
        /** Which rule found it, such as 'unknown_token'. Stable: saved dismissals use it. */
        public readonly string $code,
        public readonly string $message,
        /** "Did you mean {fan_name}?", or null. */
        public readonly ?string $suggestion = null,
        public readonly ?int $offset = null,
        public readonly int $length = 0,
        /** The exact text at offset (empty without one). */
        public readonly string $text = '',
        /** 1-based line of offset, or null without one. */
        public readonly ?int $line = null,
        /** A short piece of that line, for the panel. */
        public readonly string $quote = '',
        public readonly ?int $start = null,
        public readonly ?int $span = null,
        /** The token as the checker read it, when `text` is a longer stretch around it (spanning()). */
        public readonly string $seen = '',
        /** Where the text it's in comes from (IN_BOX, IN_GLOBAL, IN_BUILT_IN): only text in the box has a spot to Show. */
        public readonly string $source = self::IN_BOX,
        /** Whether it's new since the box was last saved: the saved text didn't have it (TemplateCheck). */
        public readonly bool $new = false,
    ) {}

    /** The token as the checker read it, for suggestions: `seen`, or `text` when they're the same. */
    public function seenText(): string
    {
        return $this->seen !== '' ? $this->seen : $this->text;
    }

    /**
     * The same finding, placed in the checked text: its line, a short quote and its
     * UTF-16 position. TemplateChecker calls this once it has every finding.
     */
    public function placed(?int $line, string $quote, ?int $start, ?int $span): self
    {
        return new self(
            $this->level,
            $this->code,
            $this->message,
            $this->suggestion,
            $this->offset,
            $this->length,
            $this->text,
            $line,
            $quote,
            $start,
            $span,
            $this->seen,
            $this->source,
            $this->new,
        );
    }

    /**
     * The same finding over another stretch of text, for one found in a cut-down copy
     * of the template (TemplateChecker, OffsetMap): from its first byte to its last,
     * as they are in the template, cut-out pieces between them included. It still
     * knows the token it was read as. Before it's placed.
     */
    public function spanning(int $offset, int $length, string $text): self
    {
        return new self($this->level, $this->code, $this->message, $this->suggestion, $offset, $length, $text, seen: $this->seenText());
    }

    /** The same finding saying something else ("When {if_x} is off, ..."). Before it's placed. */
    public function withMessage(string $message): self
    {
        return new self($this->level, $this->code, $message, $this->suggestion, $this->offset, $this->length, $this->text, seen: $this->seen);
    }

    /** The same finding with a suggestion ("Did you mean {fan_name}?"). */
    public function withSuggestion(?string $suggestion): self
    {
        return new self(
            $this->level,
            $this->code,
            $this->message,
            $suggestion,
            $this->offset,
            $this->length,
            $this->text,
            $this->line,
            $this->quote,
            $this->start,
            $this->span,
            $this->seen,
            $this->source,
            $this->new,
        );
    }

    /**
     * The same finding in text from somewhere else ($source): a Global or built-in
     * template an empty box hands on to. That text isn't in the box, so it has no spot
     * to Show there; where it is in its own template stays in `line` and `quote`.
     */
    public function from(string $source): self
    {
        $here = $source === self::IN_BOX;
        return new self(
            $this->level,
            $this->code,
            $this->message,
            $this->suggestion,
            $this->offset,
            $this->length,
            $this->text,
            $this->line,
            $this->quote,
            $here ? $this->start : null,
            $here ? $this->span : null,
            $this->seen,
            $source,
            $this->new,
        );
    }

    /** The same finding, marked as new since the box was last saved. */
    public function asNew(): self
    {
        return new self(
            $this->level,
            $this->code,
            $this->message,
            $this->suggestion,
            $this->offset,
            $this->length,
            $this->text,
            $this->line,
            $this->quote,
            $this->start,
            $this->span,
            $this->seen,
            $this->source,
            true,
        );
    }

    /**
     * What identifies this finding apart from where it is: its rule and its exact
     * text, so editing elsewhere in the template doesn't change it, and a new
     * mistake in the same template does.
     */
    public function signature(): string
    {
        return hash('sha256', $this->code . "\n" . $this->text);
    }

    /**
     * The finding as the panel gets it. Every string is valid UTF-8 (text from an
     * invalid template is scrubbed), so json_encode() never fails on it.
     *
     * @return array{level: string, code: string, message: string, suggestion: ?string, line: ?int, quote: string, text: string, start: ?int, length: ?int, source: string, new: bool}
     */
    public function toArray(): array
    {
        return [
            'level'      => $this->level,
            'code'       => $this->code,
            'message'    => self::scrub($this->message),
            'suggestion' => $this->suggestion === null ? null : self::scrub($this->suggestion),
            'line'       => $this->line,
            'quote'      => self::scrub($this->quote),
            'text'       => self::scrub($this->text),
            'start'      => $this->start,
            'length'     => $this->span,
            'source'     => $this->source,
            'new'        => $this->new,
        ];
    }

    private static function scrub(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }
}
