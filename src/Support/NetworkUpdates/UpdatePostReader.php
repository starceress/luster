<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Reads one network update post (TFL or TAFL) and works out which listings it
 names and what it says about each: open for application, at risk, safe again,
 or taken. Built from how both networks really write their posts.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

/**
 * Post HTML → mentions.
 *
 * The post is read as lines: each paragraph (and each heading element) split at
 * <br>. A line starting in bold (<strong>/<b>, with any <u> or <span> around or
 * inside) is a heading line; a line that's only <i>...</i> is a group label (TFL's
 * sub-category); anything else is filler ("No forms received."), prose ("The
 * following fanlistings are scheduled for removal on ...") or a list of subjects
 * split on ";", each keeping its <a href>.
 *
 * A section runs from its heading to the next heading, across paragraphs. The
 * heading is the bold part, plus a "(... open for application)" written straight
 * after it (TAFL); whatever else follows on the line belongs to the section.
 *
 * Headings come in three kinds (classify()):
 *  1. Main headings set the status, first rule that fits: "open for application"
 *     not after "not" = available; "removed from troubles/overdue" = cleared;
 *     overdue, troubled, pending removal, extension, report forms = at risk;
 *     finished, updated, moved, upcoming = taken; a bare "Closed" ("Closed:",
 *     "Closed Movies": no bracket, nothing negative) = available (TAFL writes it
 *     so; a closed listing is open for application on both networks).
 *  2. Trouble reasons (inactivity, dead link, codes, ...) take the status of the
 *     main heading above them, or are at risk in a post whose title says Troubles.
 *  3. Anything else is unknown: recorded, every line under it skipped until the
 *     next heading, and it ends the main heading above it, so nothing is ever
 *     guessed from what came before.
 *
 * Deadlines, only on at-risk mentions, nearest first: the subject's own date
 * ("Subject (Dec 2nd)", or a line starting "<em>07 Dec 2026</em>:"); the heading's
 * ("Granted extension (until 27 November 2026)"); the section's prose (prose that
 * opens the section or says "above"; or prose pointing down, "the following",
 * that comes after the previous section's subjects or filler, as TAFL writes it);
 * the same for the main heading above a trouble reason; a warning's date
 * ("Pending Removal" or "Troubled X" with a date and no subjects of its own, whose
 * listings come under the headings after it, until a heading that isn't at risk;
 * never from or onto an extension); and the post's prose before its first heading.
 * A date more than a month before the post is a typo and is ignored; a date
 * without a year is the first one that isn't (last year's, this year's or next).
 *
 * Bump VERSION whenever a change here can read a stored post differently: every
 * stored post is then read again (see the plan, "A new reader version").
 */
final class UpdatePostReader
{
    public const VERSION = 2;

    /** Headings naming why a listing is in trouble. Matched at the start of the heading. */
    private const TROUBLE_REASONS = ['inactivity', 'dead link', 'codes', 'navigation', 'tfl link', 'tafl link', 'temporary layout'];

    private const BLOCK_TAGS = [
        'p', 'div', 'li', 'ul', 'ol', 'blockquote', 'table', 'tr', 'td', 'th', 'section', 'article', 'hr',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    ];

    private const HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /** A date more than this many days before its post is a typo and is ignored. */
    private const OLDEST_DEADLINE_DAYS = 31;

    /** A "subject" longer than this is a sentence, not a listing. */
    private const MAX_SUBJECT_LENGTH = 120;

    /** Lines starting like this are prose (lower case). */
    private const PROSE_STARTS = ['the following', 'owners of', 'if your', 'please'];

    private const MONTH_PATTERN = '(january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sept|sep|oct|nov|dec)\.?';

    private const DAY_PATTERN = '(\d{1,2})(?:st|nd|rd|th)?';

    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    private const NO_FLAGS = ['bold' => false, 'italic' => false, 'em' => false, 'href' => ''];

    /**
     * Changes whenever anything that changes how the post is read changes: the
     * reader's VERSION, the title, the categories, the body, or the publish time
     * (dates without a year, and the typo check, are worked out from it).
     */
    public static function readHash(UpdatePost $post): string
    {
        return hash('sha256', (string) json_encode(
            [self::VERSION, $post->title, $post->categories, $post->html, $post->publishedAt],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    public static function read(UpdatePost $post): PostReading
    {
        $troublesPost = preg_match('/\btroubles?\b/i', $post->title) === 1;

        /** @var list<array{status: string, heading: string, headingDate: ?string, proseDate: ?string, umbrella: ?string, hasSubjects: bool, hasContent: bool, parent: ?int}> $sections */
        $sections     = [];
        $section      = null;  // the section lines go into; null before the first heading
        $main         = null;  // the main heading trouble reasons belong to
        $skipping     = false; // under a heading Luster doesn't know
        $seenHeading  = false;
        $group        = '';
        $carried      = null;  // a prose date leading into the next heading
        $umbrella     = null;  // the date of a warning whose listings come under the headings after it
        $intro        = null;  // a prose date before the first heading
        $found        = [];
        $unrecognised = [];

        foreach (self::lines($post->html) as $runs) {
            $heading = self::splitHeading($runs);

            if ($heading !== null) {
                [$headingText, $runs] = $heading;
                $seenHeading = true;
                $group       = '';

                // An at-risk section with a date and no subjects of its own ("Pending
                // Removal: the following are scheduled for removal on ...", "Troubled
                // Movies: ...") is a warning about the lists under the headings after it.
                // An extension's date is its own end date, never a warning for others.
                if ($section !== null) {
                    $before = $sections[$section];
                    $date   = $before['proseDate'] ?? $before['headingDate'];
                    if ($before['status'] === UpdateMention::AT_RISK && !$before['hasSubjects'] && $date !== null
                        && preg_match('/\bextensions?\b/iu', $before['heading']) !== 1) {
                        $umbrella = $date;
                    }
                }

                [$kind, $status] = self::classify($headingText);
                $parent = null;
                if ($kind === 'reason') {
                    if ($main !== null) {
                        $status = $sections[$main]['status'];
                        $parent = $main;
                    } elseif ($troublesPost) {
                        $status = UpdateMention::AT_RISK;
                    }
                }

                if ($status === null) {
                    $unrecognised[] = $headingText;
                    $main     = null;
                    $section  = null;
                    $skipping = true;
                    $carried  = null;
                    $umbrella = null;
                    continue;
                }

                // Safe again, open or taken: the warning above is over.
                if ($status !== UpdateMention::AT_RISK) {
                    $umbrella = null;
                }

                $sections[] = [
                    'status'      => $status,
                    'heading'     => $headingText,
                    'headingDate' => self::findDate($headingText, $post->publishedAt),
                    'proseDate'   => $carried,
                    // An extension has its own end date, never the removal date above it.
                    'umbrella'    => preg_match('/\bextensions?\b/iu', $headingText) === 1 ? null : $umbrella,
                    'hasSubjects' => false,
                    'hasContent'  => false,
                    'parent'      => $parent,
                ];
                $section  = array_key_last($sections);
                $carried  = null;
                $skipping = false;
                if ($kind === 'main') {
                    $main = $section;
                }

                if (self::text($runs) === '') {
                    continue;
                }
                // What follows the heading on its line belongs to the new section.
            } elseif ($skipping) {
                continue;
            } elseif (self::isGroupLabel($runs)) {
                $group = self::text($runs);
                continue;
            }

            $atRisk   = $section !== null && $sections[$section]['status'] === UpdateMention::AT_RISK;
            $lineDate = null;
            if ($atRisk) {
                [$lineDate, $runs] = self::leadingDate($runs, $post->publishedAt);
            }

            $text = self::text($runs);
            if ($text === '') {
                continue;
            }
            $hasLink = self::hasLink($runs);

            if (self::isFiller($text, $hasLink)) {
                if ($section !== null) {
                    $sections[$section]['hasContent'] = true;
                }
                continue;
            }

            if (self::isProse($text, $hasLink)) {
                $date = self::findDate($text, $post->publishedAt);
                if ($date === null) {
                    continue;
                }
                if (!$seenHeading) {
                    $intro ??= $date;
                    continue;
                }
                if ($section === null) {
                    continue;
                }

                // Which listings a sentence's date is for: those above it when it says
                // "above"; this section's when it opens the section (nothing before it,
                // not even "None."); the next heading's when it comes after this
                // section's subjects or filler and points down ("the following",
                // "below"), as TAFL writes it. Otherwise it isn't clear, and no date is
                // better than a wrong one.
                if (preg_match('/\babove\b/iu', $text) === 1 || !$sections[$section]['hasContent']) {
                    $sections[$section]['proseDate'] ??= $date;
                } elseif (preg_match('/\b(?:following|below)\b/iu', $text) === 1) {
                    $carried = $date;
                }
                continue;
            }

            if ($section === null) {
                continue;
            }

            foreach (self::items($runs) as [$subject, $link]) {
                $ownDate = $lineDate;
                if ($atRisk) {
                    [$subject, $subjectDate] = self::trailingDate($subject, $post->publishedAt);
                    $ownDate = $subjectDate ?? $ownDate;
                }
                if ($subject === '' || mb_strlen($subject, 'UTF-8') > self::MAX_SUBJECT_LENGTH) {
                    continue;
                }
                $found[] = [$section, $subject, $link, $group, $ownDate];
                $sections[$section]['hasSubjects'] = true;
                $sections[$section]['hasContent']  = true;
            }
        }

        $mentions = [];
        foreach ($found as [$index, $subject, $link, $groupLabel, $ownDate]) {
            $at       = $sections[$index];
            $deadline = null;
            if ($at['status'] === UpdateMention::AT_RISK) {
                $parent   = $at['parent'] !== null ? $sections[$at['parent']] : null;
                $deadline = $ownDate ?? $at['headingDate'] ?? $at['proseDate']
                    ?? ($parent['headingDate'] ?? null) ?? ($parent['proseDate'] ?? null)
                    ?? $at['umbrella'] ?? $intro;
            }

            $mention = new UpdateMention($at['status'], $subject, $link, $groupLabel, $at['heading'], $deadline);
            $key     = $mention->mentionKey();

            // The same listing twice under one status (two trouble reasons) is one
            // mention, with the earlier date. Spelled differently ("C++" and "C#" read
            // alike here), the other spelling is kept with it (version 2).
            $mentions[$key] = isset($mentions[$key])
                ? $mentions[$key]->withDeadline(self::earlier($mentions[$key]->deadline, $deadline))->withSpelling($subject)
                : $mention;
        }

        return new PostReading(array_values($mentions), $unrecognised);
    }

    /**
     * What kind of heading this is.
     *
     * @return array{0: string, 1: ?string} [main|reason|unknown, status or null]
     */
    private static function classify(string $heading): array
    {
        $h = self::plainLower($heading);

        $notOpen = preg_match('/\bnot\s+open\s+for\s+applications?\b/u', $h) === 1;

        if (!$notOpen && preg_match('/\bopen\s+for\s+applications?\b/u', $h) === 1) {
            return ['main', UpdateMention::AVAILABLE];
        }
        if (preg_match('/\bremoved\s+from\s+(?:troubles|overdue)\b/u', $h) === 1) {
            return ['main', UpdateMention::CLEARED];
        }
        if (preg_match('/\b(?:overdue|troubled|troubles|pending\s+removals?|extensions?|report\s+forms|report\/contact\s+forms)\b/u', $h) === 1) {
            return ['main', UpdateMention::AT_RISK];
        }
        if (preg_match('/\b(?:finished|updated|moved|upcoming)\b/u', $h) === 1) {
            return ['main', UpdateMention::TAKEN];
        }
        // TAFL's bare "Closed" ("Closed:", "Closed Movies"): the word, then only plain
        // words, with no bracket and nothing negative. Anything else with "closed" in it
        // ("Closed (not open)") is left unknown rather than guessed.
        if (preg_match('/^closed(?:\s+[\p{L}\p{N}&\/\'.-]+)*\s*:?$/u', $h) === 1
            && preg_match('/\b(?:not|no|never)\b/u', $h) !== 1) {
            return ['main', UpdateMention::AVAILABLE];
        }

        foreach (self::TROUBLE_REASONS as $reason) {
            if (str_starts_with($h, $reason)) {
                return ['reason', null];
            }
        }

        return ['unknown', null];
    }

    // -----------------------------------------------------------------------
    // Lines and runs
    // -----------------------------------------------------------------------

    /**
     * The post as lines, each a list of runs: a piece of text and how it's marked
     * (bold, italic, em, the link it's in).
     *
     * @return list<list<array{text: string, bold: bool, italic: bool, em: bool, href: string}>>
     */
    private static function lines(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $doc      = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            // The XML declaration makes libxml read the HTML as UTF-8.
            $doc->loadHTML(
                '<?xml encoding="UTF-8"?><html><body><div>' . $html . '</div></body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return [];
        }

        $lines   = [];
        $current = [];
        self::walk($body, self::NO_FLAGS, $lines, $current);
        self::flush($lines, $current);

        return $lines;
    }

    /**
     * @param array{bold: bool, italic: bool, em: bool, href: string} $flags
     * @param list<list<array{text: string, bold: bool, italic: bool, em: bool, href: string}>> $lines
     * @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $current
     */
    private static function walk(\DOMNode $node, array $flags, array &$lines, array &$current): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $current[] = ['text' => $child->data] + $flags;
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);
            if ($tag === 'script' || $tag === 'style') {
                continue;
            }
            if ($tag === 'br') {
                self::flush($lines, $current);
                continue;
            }

            $block = in_array($tag, self::BLOCK_TAGS, true);
            if ($block) {
                self::flush($lines, $current);
            }

            $inner = $flags;
            if ($tag === 'strong' || $tag === 'b' || in_array($tag, self::HEADING_TAGS, true)) {
                $inner['bold'] = true;
            }
            if ($tag === 'i') {
                $inner['italic'] = true;
            }
            if ($tag === 'em') {
                $inner['em'] = true;
            }
            if ($tag === 'a' && $child->hasAttribute('href')) {
                $inner['href'] = trim($child->getAttribute('href'));
            }

            self::walk($child, $inner, $lines, $current);

            if ($block) {
                self::flush($lines, $current);
            }
        }
    }

    /**
     * @param list<list<array{text: string, bold: bool, italic: bool, em: bool, href: string}>> $lines
     * @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $current
     */
    private static function flush(array &$lines, array &$current): void
    {
        if (self::text($current) !== '') {
            $lines[] = $current;
        }
        $current = [];
    }

    /**
     * [heading text, the rest of the line] when the line starts in bold, else null.
     *
     * @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs
     * @return array{0: string, 1: list<array{text: string, bold: bool, italic: bool, em: bool, href: string}>}|null
     */
    private static function splitHeading(array $runs): ?array
    {
        $i     = 0;
        $count = count($runs);
        while ($i < $count && self::isBlank($runs[$i]['text'])) {
            $i++;
        }
        if ($i >= $count || !$runs[$i]['bold']) {
            return null;
        }

        $heading = '';
        while ($i < $count && ($runs[$i]['bold'] || self::isBlank($runs[$i]['text']))) {
            $heading .= $runs[$i]['text'];
            $i++;
        }

        $heading = self::squash($heading);
        if ($heading === '') {
            return null;
        }

        // TAFL writes the bracket after the bold: "<b>Closed:</b> (<i>OPEN</i> for application)".
        // Any bracket there that says whether it's open belongs to the heading, so a
        // "(not open)" can never be left behind as a subject, or read past.
        // A colon or dash may sit between the bold and the bracket ("<b>Closed</b>: (...)").
        $rest = array_slice($runs, $i);
        if (preg_match('/^[\s\x{00A0}:\x{2013}\x{2014}-]*(\([^()]*\b(?:open|applications?)\b[^()]*\))/iu', self::joined($rest), $m) === 1) {
            $heading .= ' ' . self::squash($m[1]);
            $rest     = self::dropBytes($rest, strlen($m[0]));
        }

        return [$heading, self::trimStart($rest)];
    }

    /** @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs */
    private static function isGroupLabel(array $runs): bool
    {
        $any = false;
        foreach ($runs as $run) {
            if (self::isBlank($run['text'])) {
                continue;
            }
            if (!$run['italic'] || $run['bold'] || $run['href'] !== '') {
                return false;
            }
            $any = true;
        }

        return $any;
    }

    /**
     * A line that opens with a date in <em>, followed by ":" (TFL's extensions):
     * the date, and the line without it.
     *
     * @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs
     * @return array{0: ?string, 1: list<array{text: string, bold: bool, italic: bool, em: bool, href: string}>}
     */
    private static function leadingDate(array $runs, int $publishedAt): array
    {
        $i     = 0;
        $count = count($runs);
        while ($i < $count && self::isBlank($runs[$i]['text'])) {
            $i++;
        }
        if ($i >= $count || !$runs[$i]['em']) {
            return [null, $runs];
        }

        $date = self::wholeDate($runs[$i]['text'], $publishedAt);
        $rest = array_slice($runs, $i + 1);
        // Only "<em>date</em>: Subject". A date with no colon after it may be the name.
        if ($date === null || preg_match('/^[\s\x{00A0}]*:/u', self::joined($rest)) !== 1) {
            return [null, $runs];
        }

        return [$date, self::trimStart($rest)];
    }

    /**
     * The line split on ";" into [subject, link] pairs. A subject's link is the
     * first link inside it ("Series: <a>Character</a>" keeps the whole text).
     *
     * @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs
     * @return list<array{0: string, 1: string}>
     */
    private static function items(array $runs): array
    {
        $items = [['', '']];

        foreach ($runs as $run) {
            foreach (explode(';', $run['text']) as $n => $part) {
                if ($n > 0) {
                    $items[] = ['', ''];
                }
                $last = array_key_last($items);
                $items[$last][0] .= $part;
                if ($run['href'] !== '' && $items[$last][1] === '' && !self::isBlank($part)) {
                    $items[$last][1] = $run['href'];
                }
            }
        }

        $out = [];
        foreach ($items as [$text, $href]) {
            $text = self::squash($text);
            if ($text !== '') {
                $out[] = [$text, $href];
            }
        }

        return $out;
    }

    private static function isFiller(string $text, bool $hasLink): bool
    {
        return !$hasLink
            && preg_match('/^(?:no\s|none\b)/iu', $text) === 1
            && str_ends_with($text, '.');
    }

    private static function isProse(string $text, bool $hasLink): bool
    {
        $lower = mb_strtolower($text, 'UTF-8');
        foreach (self::PROSE_STARTS as $start) {
            if (str_starts_with($lower, $start)) {
                return true;
            }
        }

        return !$hasLink
            && !str_contains($text, ';')
            && str_ends_with($text, '.')
            && count(preg_split('/\s+/u', $text) ?: []) >= 8;
    }

    // -----------------------------------------------------------------------
    // Dates
    // -----------------------------------------------------------------------

    /** The first full date (with a year) anywhere in $text, as Y-m-d. */
    private static function findDate(string $text, int $publishedAt): ?string
    {
        $best = null;
        foreach (self::datePatterns(true) as [$pattern, $order]) {
            if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE) === 1) {
                $date = self::dateFrom($m, $order, $publishedAt);
                if ($date !== null && ($best === null || $m[0][1] < $best[1])) {
                    $best = [$date, $m[0][1]];
                }
            }
        }

        return $best[0] ?? null;
    }

    /** $text when it's nothing but a date (a year not needed), as Y-m-d. */
    private static function wholeDate(string $text, int $publishedAt): ?string
    {
        $text = self::squash($text);
        foreach ([...self::datePatterns(true), ...self::datePatterns(false)] as [$pattern, $order]) {
            $whole = '/^' . substr($pattern, 1, -3) . '$/iu';
            if (preg_match($whole, $text, $m) === 1) {
                return self::dateFrom(array_map(static fn(string $v): array => [$v, 0], $m), $order, $publishedAt);
            }
        }

        return null;
    }

    /**
     * A date in brackets at the end of a subject ("Name (Dec 2nd)", "Name (until 27
     * November 2026)"): [the subject without it, the date]. A bracket that isn't a
     * date ("(1984)", "(Purin)") stays part of the name.
     *
     * @return array{0: string, 1: ?string}
     */
    private static function trailingDate(string $subject, int $publishedAt): array
    {
        if (preg_match('/^(.*?)\s*\(\s*(?:until\s+)?([^()]+?)\s*\)\s*$/iu', $subject, $m) === 1) {
            $date = self::wholeDate($m[2], $publishedAt);
            if ($date !== null) {
                return [trim($m[1]), $date];
            }
        }

        return [$subject, null];
    }

    /**
     * Each pattern with the order of its groups: 'dmy', 'mdy', 'dm' or 'md'.
     * Patterns end in "/iu" (wholeDate() takes them apart at that point).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function datePatterns(bool $withYear): array
    {
        $month = self::MONTH_PATTERN;
        $day   = self::DAY_PATTERN;

        return $withYear
            ? [
                ['/\b' . $day . '\s+' . $month . ',?\s+(\d{4})\b/iu', 'dmy'],
                ['/\b' . $month . '\s+' . $day . ',?\s+(\d{4})\b/iu', 'mdy'],
            ]
            : [
                ['/\b' . $day . '\s+' . $month . '\b/iu', 'dm'],
                ['/\b' . $month . '\s+' . $day . '\b/iu', 'md'],
            ];
    }

    /**
     * @param array<int, array{0: string, 1: int}> $m
     */
    private static function dateFrom(array $m, string $order, int $publishedAt): ?string
    {
        [$day, $month, $year] = match ($order) {
            'dmy' => [$m[1][0], $m[2][0], $m[3][0]],
            'mdy' => [$m[2][0], $m[1][0], $m[3][0]],
            'dm'  => [$m[1][0], $m[2][0], null],
            default => [$m[2][0], $m[1][0], null],
        };

        $monthNumber = self::MONTHS[substr(strtolower($month), 0, 3)] ?? null;
        if ($monthNumber === null) {
            return null;
        }
        $dayNumber = (int) $day;

        // Every date Luster reads is a removal or an extension date, so it can't be long
        // before the post: one over a month earlier is a typo ("November 27, 2025" in a
        // November 2026 post), and no date is better than a wrong one.
        $earliest = gmdate('Y-m-d', $publishedAt - self::OLDEST_DEADLINE_DAYS * 86400);

        if ($year === null) {
            // No year: the first one that isn't more than a month before the post. So
            // "(Dec 1st)" in a Dec 2 post is yesterday, not next December; "(Dec 30th)"
            // in a Jan 2 post is three days ago, last year; "(Jan 3rd)" in a late-December
            // post is next year's.
            $postYear   = (int) gmdate('Y', $publishedAt);
            $yearNumber = null;
            foreach ([$postYear - 1, $postYear, $postYear + 1] as $candidate) {
                if (checkdate($monthNumber, $dayNumber, $candidate)
                    && sprintf('%04d-%02d-%02d', $candidate, $monthNumber, $dayNumber) >= $earliest) {
                    $yearNumber = $candidate;
                    break;
                }
            }
            if ($yearNumber === null) {
                return null;
            }
        } else {
            $yearNumber = (int) $year;
        }

        if ($yearNumber < 2000 || $yearNumber > 2100 || !checkdate($monthNumber, $dayNumber, $yearNumber)) {
            return null;
        }

        $date = sprintf('%04d-%02d-%02d', $yearNumber, $monthNumber, $dayNumber);

        return $date < $earliest ? null : $date;
    }

    private static function earlier(?string $a, ?string $b): ?string
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return $a <= $b ? $a : $b;
    }

    // -----------------------------------------------------------------------
    // Text helpers
    // -----------------------------------------------------------------------

    /** @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs */
    private static function joined(array $runs): string
    {
        $text = '';
        foreach ($runs as $run) {
            $text .= $run['text'];
        }

        return $text;
    }

    /** @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs */
    private static function text(array $runs): string
    {
        return self::squash(self::joined($runs));
    }

    /** @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs */
    private static function hasLink(array $runs): bool
    {
        foreach ($runs as $run) {
            if ($run['href'] !== '' && !self::isBlank($run['text'])) {
                return true;
            }
        }

        return false;
    }

    /** Spaces (the no-break one included) squashed to one, and trimmed. */
    private static function squash(string $text): string
    {
        $squashed = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);

        return trim($squashed ?? $text);
    }

    private static function isBlank(string $text): bool
    {
        return self::squash($text) === '';
    }

    /** Lower case, dashes as "-", spaces squashed: for comparing headings. */
    private static function plainLower(string $text): string
    {
        $text = str_replace(["\u{2013}", "\u{2014}"], '-', $text);

        return mb_strtolower(self::squash($text), 'UTF-8');
    }

    /**
     * $runs without their first $bytes bytes.
     *
     * @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs
     * @return list<array{text: string, bold: bool, italic: bool, em: bool, href: string}>
     */
    private static function dropBytes(array $runs, int $bytes): array
    {
        $out = [];
        foreach ($runs as $run) {
            if ($bytes <= 0) {
                $out[] = $run;
                continue;
            }
            $length = strlen($run['text']);
            if ($length <= $bytes) {
                $bytes -= $length;
                continue;
            }
            $run['text'] = substr($run['text'], $bytes);
            $bytes       = 0;
            $out[]       = $run;
        }

        return $out;
    }

    /**
     * $runs without the spaces and colons they start with.
     *
     * @param list<array{text: string, bold: bool, italic: bool, em: bool, href: string}> $runs
     * @return list<array{text: string, bold: bool, italic: bool, em: bool, href: string}>
     */
    private static function trimStart(array $runs): array
    {
        while ($runs !== []) {
            $trimmed = preg_replace('/^[\s\x{00A0}:]+/u', '', $runs[0]['text']) ?? $runs[0]['text'];
            if ($trimmed === '') {
                array_shift($runs);
                continue;
            }
            $runs[0]['text'] = $trimmed;
            break;
        }

        return $runs;
    }
}
