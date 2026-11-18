<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

/** One page the web server sent back. */
final class Page
{
    public function __construct(
        public readonly int $status,
        public readonly string $url,
        public readonly string $body,
        /** Its Content-Type header, as sent ('' when there was none). */
        public readonly string $contentType = '',
    ) {}

    public function contains(string $text): bool
    {
        return str_contains($this->body, $text);
    }

    /** The value of a hidden form field on this page, or '' if it isn't there. */
    public function hiddenValue(string $name): string
    {
        $quoted = preg_quote($name, '/');
        if (preg_match('/name="' . $quoted . '"[^>]*\bvalue="([^"]*)"/', $this->body, $found) === 1) {
            return html_entity_decode($found[1], ENT_QUOTES);
        }

        return '';
    }

    /** The page as a person reads it, without the HTML. */
    public function text(): string
    {
        $withoutCode = (string) preg_replace('#<(style|script)\b.*?</\1>#si', ' ', $this->body);

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($withoutCode)));
    }

    /** The start of the page as plain text, for explaining a failure. */
    public function excerpt(int $length = 400): string
    {
        return 'HTTP ' . $this->status . ' at ' . $this->url . ': ' . substr($this->text(), 0, $length);
    }
}
