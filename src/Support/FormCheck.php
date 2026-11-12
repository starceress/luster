<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What FormGuard::check() found when a public form came in: either the
 message to show the fan, or the entry the form was shown with (which holds
 its question's answer, for Captcha::validate()).
*/

declare(strict_types=1);

namespace Luster\Support;

final class FormCheck
{
    /** @param array<string,mixed> $entry */
    private function __construct(
        public readonly ?string $message,
        private readonly array $entry,
    ) {}

    /** @param array<string,mixed> $entry The form's entry, taken out of the session. */
    public static function passed(array $entry): self
    {
        return new self(null, $entry);
    }

    /** $message is shown to the fan, with what they typed kept. */
    public static function refused(string $message): self
    {
        return new self($message, []);
    }

    public function ok(): bool
    {
        return $this->message === null;
    }

    /**
     * What was kept with the form's question: its accepted answers, normalised
     * (Captcha). Null when it had no question, or the check failed.
     */
    public function answer(): mixed
    {
        return $this->entry['answer'] ?? null;
    }
}
