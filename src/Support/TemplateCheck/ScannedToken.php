<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One {...} the Template Checker's scanner found in a template.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * A token as written: a value ({fan_name}), or a block's opening or closing tag
 * ({if_x}, {/if_x}, {each_x}, {/each_x}).
 */
final class ScannedToken
{
    public const VALUE = 'value';
    public const OPEN  = 'open';
    public const CLOSE = 'close';

    public const IF   = 'if';
    public const EACH = 'each';

    /** In the page's own text. */
    public const IN_TEXT = 'text';
    /** Inside <!-- -->: the token is still filled, but nobody sees it. */
    public const IN_COMMENT = 'comment';
    /** Inside <style>, <script> or a style="" attribute, where braces are CSS or script. */
    public const IN_CODE = 'code';

    public function __construct(
        /** Byte offset of the opening brace. */
        public readonly int $offset,
        /** The token as written, braces included, such as '{fan_name}'. */
        public readonly string $raw,
        /** VALUE, OPEN or CLOSE. */
        public readonly string $kind,
        /** IF or EACH for a block's tag, null for a value. */
        public readonly ?string $block,
        /**
         * A value's name, as written between the braces ('fan_name', or '/x' for a
         * closing tag that isn't a block's); a block's name without its prefix
         * ('x' for {if_x}, {/if_x}, {each_x} and {/each_x}).
         */
        public readonly string $name,
        /** IN_TEXT, IN_COMMENT or IN_CODE. */
        public readonly string $where,
        /** Inside an HTML tag's own markup (an attribute), not between tags. */
        public readonly bool $inTag = false,
    ) {}

    public function length(): int
    {
        return strlen($this->raw);
    }

    public function isBlockTag(): bool
    {
        return $this->block !== null;
    }

    /** The block's opening tag as written, such as '{if_x}' or '{each_member}'. */
    public function openTag(): string
    {
        return '{' . $this->block . '_' . $this->name . '}';
    }

    /** The block's closing tag as written, such as '{/if_x}'. */
    public function closeTag(): string
    {
        return '{/' . $this->block . '_' . $this->name . '}';
    }

    /** A key for the block this tag belongs to, the same for its opening and closing tags. */
    public function blockKey(): string
    {
        return $this->block . ':' . $this->name;
    }
}
