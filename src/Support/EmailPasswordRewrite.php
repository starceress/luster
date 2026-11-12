<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Works out what an owner's email would say without its password token. Luster
 only suggests this: the owner sees it next to their own words and has to confirm
 it, so nothing here ever changes an email by itself.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Repositories\EmailTemplateRepo;

/**
 * Takes out whole sentences rather than swapping the token for something else,
 * because "Your password is {fan_password}" doesn't mean anything with the end
 * cut off.
 */
final class EmailPasswordRewrite
{
    /** What Luster's own emails used to say. A saved copy of them is the most common email this sees. */
    private const OLD_SENTENCES = [
        'Keep your password somewhere safe! If you ever need to reset your password,' => 'If you ever need to reset your password,',
        'Keep your password somewhere safe! If you ever need to reset it,'            => 'If you ever need to reset your password,',
    ];

    /**
     * What the KIM sign-up email used to say about its link, longest first. That link
     * only lasts a while, so "if you ever need to" isn't true there: a saved copy gets
     * EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE instead. The Join email's link is
     * the Reset page itself, so its sentence stays as it is.
     */
    private const OLD_KIM_SIGNUP_SENTENCES = [
        'Keep your password somewhere safe! If you ever need to reset your password, you can do so at: {reset_url}.',
        'Keep your password somewhere safe! If you ever need to reset it, you can do so at: {reset_url}.',
        'If you ever need to reset your password, you can do so at: {reset_url}.',
    ];

    /**
     * @return array{subject: string, body: string, removed: list<string>} The new
     *         words, and each piece that came out, so the owner can see what went.
     */
    public static function suggest(string $type, string $subject, string $body): array
    {
        $removed = [];

        $newSubject = self::withoutPasswordSentences($subject, $removed);
        $newBody    = self::withoutPasswordSentences($body, $removed);

        if ($type === EmailTemplateRepo::TYPE_KIM_SIGNUP) {
            foreach (self::OLD_KIM_SIGNUP_SENTENCES as $old) {
                if (str_contains($newBody, $old)) {
                    $newBody   = str_replace($old, EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE, $newBody);
                    $removed[] = $old;
                }
            }
        }

        foreach (self::OLD_SENTENCES as $old => $new) {
            if (str_contains($newBody, $old)) {
                $newBody   = str_replace($old, $new, $newBody);
                $removed[] = 'Keep your password somewhere safe!';
            }
        }

        // A blank subject would turn the email off, and a blank body would send nothing.
        if ($newSubject === '' && trim($subject) !== '') {
            $newSubject = EmailTemplateRepo::defaultSubject($type);
        }
        if ($newBody === '') {
            $newBody = EmailTemplateRepo::defaultBody($type);
        }

        return ['subject' => $newSubject, 'body' => $newBody, 'removed' => $removed];
    }

    /** @param list<string> $removed */
    private static function withoutPasswordSentences(string $text, array &$removed): string
    {
        $kept = [];

        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
            if (!EmailPasswordReminder::mentionsPassword($line)) {
                $kept[] = $line;
                continue;
            }

            $otherSentences = [];
            foreach (preg_split('/(?<=[.!?])\s+/', trim($line)) ?: [] as $sentence) {
                if (EmailPasswordReminder::mentionsPassword($sentence)) {
                    $removed[] = $sentence;
                } else {
                    $otherSentences[] = $sentence;
                }
            }

            if ($otherSentences !== []) {
                $kept[] = implode(' ', $otherSentences);
                continue;
            }

            // A label on the line above ("Your password:") means nothing on its own.
            $previous = end($kept);
            if (is_string($previous) && str_ends_with(rtrim($previous), ':')) {
                $removed[] = trim($previous);
                array_pop($kept);
            }
        }

        // Taking out a paragraph leaves the blank lines from either side of it.
        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)));
    }
}
