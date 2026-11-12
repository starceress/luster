<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Blocked words and the link limit on public forms (spam plan Phase C). The
 owner sets both in Settings, Spam Filtering, Blocked Words and Links.

  - Blocked words are checked in every box the fan typed in. Each controller
    passes its own form's boxes (what it would hand back if the form were
    refused), never the raw POST, so hidden values, passwords and the answer
    box are never looked at. A word only matches as a whole word: "seo"
    doesn't block "Seoul", and "vpn" doesn't catch "AuroraVpn".
  - Links are counted in message boxes only. Luster counts web addresses, not
    link tags (countLinks() spells out the rules), so markup can't hide extra
    links. With nothing saved the limit is 2; saved blank means no limit.

 Only the new-submission forms are checked (Join, Contact, Affiliate
 Application, Adoption, Code Donation, KIM Sign-Up). Member forms aren't.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Repositories\SiteSettingsRepo;

final class FormTextRules
{
    /** lstr_site_settings keys. */
    public const BLOCKED_WORDS_KEY = 'spam_blocked_words';
    public const LINK_LIMIT_KEY    = 'spam_link_limit';

    /** The link limit when the owner has never saved one. */
    public const DEFAULT_LINK_LIMIT = 2;

    /** The settings card's limits. */
    public const MAX_BLOCKED_WORDS      = 500;
    public const MAX_BLOCKED_WORD_CHARS = 100;
    public const MAX_LINK_LIMIT         = 100;

    /**
     * The most the saved list can take up: lstr_site_settings.setting_value is a TEXT
     * column, which holds 65,535 bytes. 500 words of 100 characters can be far more
     * than that once accented letters take 2 to 4 bytes each, so the total is checked too.
     */
    public const MAX_BLOCKED_WORDS_BYTES = 65535;

    public const BLOCKED_MESSAGE = "Your message has something in it this site doesn't accept. Please reword it and try again.";

    /**
     * A box longer than this is turned away before anything is checked. Callers run
     * their own length rules first (the longest box any form takes is 5,000
     * characters), so this only stops a box no form checks the length of, such as a
     * stray extra field, from being scanned at any size.
     */
    public const MAX_TEXT_BYTES = 40000;

    public const TOO_LONG_MESSAGE = 'That is more text than this form takes. Please shorten it and try again.';

    /**
     * What's wrong with a form's text, or null when nothing is. Call it after the
     * form's own length rules have passed, so it only ever scans text of a size the
     * form takes; anything over MAX_TEXT_BYTES is turned away unscanned anyway.
     * Settings are read strictly: a failed read throws, the same as any other read a
     * form needs, so a database problem never quietly turns the checks off.
     *
     * @param array<array-key, mixed> $texts    Every box the fan typed in. A box can hold a
     *                                          list (checkboxes); anything else that isn't text is skipped.
     * @param list<mixed>             $messages The message boxes, whose links are counted.
     */
    public static function problem(array $texts, array $messages, SiteSettingsRepo $settings): ?string
    {
        foreach ([...self::flatten($texts), ...self::flatten($messages)] as $text) {
            if (strlen($text) > self::MAX_TEXT_BYTES) {
                return self::TOO_LONG_MESSAGE;
            }
        }

        $words = self::parseBlockedWords((string) $settings->getStrict(self::BLOCKED_WORDS_KEY));
        if ($words !== []) {
            foreach (self::flatten($texts) as $text) {
                foreach ($words as $word) {
                    if (self::containsWord($text, $word)) {
                        return self::BLOCKED_MESSAGE;
                    }
                }
            }
        }

        $limit = self::linkLimit($settings->getStrict(self::LINK_LIMIT_KEY));
        if ($limit !== null) {
            $links = 0;
            foreach (self::flatten($messages) as $message) {
                $links += self::countLinks($message);
            }
            if ($links > $limit) {
                return $limit === 0
                    ? "Links aren't allowed here."
                    : 'Please include no more than ' . $limit . ($limit === 1 ? ' link.' : ' links.');
            }
        }

        return null;
    }

    // -----------------------------------------------------------------
    // Blocked words
    // -----------------------------------------------------------------

    /**
     * The saved list: one word, phrase or domain per line, trimmed, with blank
     * lines and repeats (ignoring capitals) left out.
     *
     * @return list<string>
     */
    public static function parseBlockedWords(string $saved): array
    {
        $words = [];
        $seen  = [];
        foreach (preg_split('/\R/u', mb_scrub($saved, 'UTF-8')) ?: [] as $line) {
            $word = trim($line);
            $key  = mb_strtolower($word, 'UTF-8');
            if ($word !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $words[]    = $word;
            }
        }

        return $words;
    }

    /**
     * Whether $word is in $text as a whole word, ignoring capitals: no letter or
     * digit right before or after it. A phrase or a domain works the same way.
     */
    public static function containsWord(string $text, string $word): bool
    {
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/iu';

        return preg_match($pattern, mb_scrub($text, 'UTF-8')) === 1;
    }

    // -----------------------------------------------------------------
    // The link limit
    // -----------------------------------------------------------------

    /**
     * The limit from its saved value: never saved (null) is DEFAULT_LINK_LIMIT,
     * saved blank is no limit (null), and a whole number is that number.
     */
    public static function linkLimit(?string $saved): ?int
    {
        if ($saved === null) {
            return self::DEFAULT_LINK_LIMIT;
        }
        $saved = trim($saved);

        return preg_match('/^\d{1,3}$/', $saved) === 1 ? (int) $saved : null;
    }

    /**
     * How many links a message has. Luster counts web addresses, not link tags:
     *
     *  - An address starts with http:// or https:// (with an optional www. straight
     *    after, which is part of it), or with www. that doesn't follow a letter, a
     *    digit or a dot. It runs until a space, a quote mark, < > [ or ], or the
     *    start of another address. So "https://a.test/?go=https://b.test" is two,
     *    and "www.a.test,www.b.test" is two.
     *  - A link is an opening <a ...>, [url] or [url=...]. Its destination is the
     *    addresses inside that opening tag. Its label runs from the end of the tag
     *    to its </a> or [/url], or, with no closing tag, to the next link or the end.
     *  - Every address counts once, wherever it is, including inside an href or
     *    [url=...]. The one exception: in a link's label, an address that's the same
     *    as one of that link's own destination addresses doesn't count again (see
     *    plainAddress()). The tags themselves count nothing.
     *
     * One pass, so the time grows with the text's length and no faster.
     */
    public static function countLinks(string $text): int
    {
        $text      = mb_scrub($text, 'UTF-8');
        $addresses = self::addresses($text);
        if ($addresses === []) {
            return 0;
        }

        // One pass over both lists, which are in order and don't overlap: each link's
        // span runs from its tag's start to its label's end, and ends before the next tag.
        $links = self::links($text);
        $link  = 0;
        $own   = []; // The current link's destination addresses, written the plain way.
        $count = 0;
        foreach ($addresses as [$start, $address]) {
            while ($link < count($links) && $links[$link]['labelEnd'] <= $start) {
                $link++;
                $own = [];
            }
            $in = $link < count($links) && $start >= $links[$link]['tagStart'];

            if ($in && $start < $links[$link]['tagEnd']) {
                $own[self::plainAddress($address)] = true; // In the tag: a destination. It counts.
                $count++;
            } elseif ($in && isset($own[self::plainAddress($address)])) {
                continue; // In the label, repeating the link's own address.
            } else {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Every address in $text, in order, as [byte offset, the address].
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function addresses(string $text): array
    {
        // Where each address starts, and its head: the scheme with its own www., or a lone www.
        preg_match_all('/https?:\/\/(?:www\.)?|(?<![\p{L}\p{N}.])www\./iu', $text, $heads, PREG_OFFSET_CAPTURE);

        $addresses = [];
        $starts    = $heads[0];
        foreach ($starts as $i => [$head, $start]) {
            $bodyStart = $start + strlen($head);
            // It ends at the next address, or at a space, quote mark, < > [ or ], whichever comes first.
            $end = isset($starts[$i + 1]) ? $starts[$i + 1][1] : strlen($text);
            if (preg_match('/[\s"\'<>\[\]]/u', $text, $stop, PREG_OFFSET_CAPTURE, $bodyStart) === 1 && $stop[0][1] < $end) {
                $end = $stop[0][1];
            }
            // A scheme or www. with nothing after it ("try https:// sometime") isn't an address.
            if ($end > $bodyStart) {
                $addresses[] = [$start, substr($text, $start, $end - $start)];
            }
        }

        return $addresses;
    }

    /**
     * Every link in $text, in order, as its opening tag's span and its label's span
     * (byte offsets, end not included).
     *
     * @return list<array{tagStart: int, tagEnd: int, labelEnd: int}>
     */
    private static function links(string $text): array
    {
        preg_match_all('/<a(?=[\s>])[^>]*>|\[url(?:=[^\]]*)?\]/i', $text, $tags, PREG_OFFSET_CAPTURE);

        $links = [];
        $count = count($tags[0]);
        foreach ($tags[0] as $i => [$tag, $tagStart]) {
            $tagEnd   = $tagStart + strlen($tag);
            $labelEnd = $i + 1 < $count ? $tags[0][$i + 1][1] : strlen($text);
            // Its own closing tag ends the label, if it comes before the next link.
            $closing = $tag[0] === '<' ? '/<\/a\s*>/i' : '/\[\/url\]/i';
            if (preg_match($closing, $text, $close, PREG_OFFSET_CAPTURE, $tagEnd) === 1 && $close[0][1] < $labelEnd) {
                $labelEnd = $close[0][1];
            }
            $links[] = ['tagStart' => $tagStart, 'tagEnd' => $tagEnd, 'labelEnd' => $labelEnd];
        }

        return $links;
    }

    /**
     * An address written the plain way, for telling whether two are the same:
     * lower-cased, without http:// or https:// and a leading www., and without
     * trailing / . , ! ? ; : and ).
     */
    private static function plainAddress(string $address): string
    {
        return rtrim(
            (string) preg_replace('/^(?:https?:\/\/)?(?:www\.)?/', '', mb_strtolower($address, 'UTF-8')),
            '/.,!?;:)',
        );
    }

    /**
     * Each piece of text in $values, including inside lists (checkbox answers).
     *
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private static function flatten(array $values): array
    {
        $texts = [];
        array_walk_recursive($values, static function (mixed $value) use (&$texts): void {
            if (is_string($value) && $value !== '') {
                $texts[] = $value;
            }
        });

        return $texts;
    }
}
