<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What one Compare with Fanatically found (plan design F): each section compared,
 couldn't be read, or not compared yet, with what differs and of which kind.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * A Compare's result, saved in its run's `checks` (ImportRuns::saveChecks()).
 *
 * Every difference has a kind, and Luster only claims what it can prove:
 *  - EXPECTED: a reason the import itself gave or that the data shows (a listing it
 *    left out, with why);
 *  - UNKNOWN: Luster can't tell why (a value that differs: changed in Fanatically or
 *    in Luster since the import);
 *  - CHECK: anything else, for the owner to look at.
 *
 * A section is COMPARED, UNREAD (with why) or NOT_YET (a part of Compare that isn't
 * built yet). Nothing ever says "all match" for a section that wasn't compared.
 *
 * Counts are always whole. Lists keep at most LIST_CAP items per group (a listing)
 * and kind, and encode() halves the longest lists further when the saved result would
 * be over its budget; each list says how many it left out ('cut').
 *
 * Never holds a connection detail, a path, a password or a hash: a copy is named by
 * kind (WhatItReads), and items are titles, numbers and member addresses.
 */
final class FanaticallyComparison
{
    public const FORMAT = 1;

    public const EXPECTED = 'expected';
    public const UNKNOWN  = 'unknown';
    public const CHECK    = 'check';
    public const KINDS    = [self::CHECK, self::UNKNOWN, self::EXPECTED];

    public const COMPARED = 'compared';
    public const UNREAD   = 'unread';
    public const NOT_YET  = 'not_yet';

    /** The sections, in the order the page shows them. */
    public const SECTIONS = [
        'listings'   => 'Listings',
        'members'    => 'Members',
        'queued'     => 'Queued updates',
        'codes'      => 'Codes, sizes and donors',
        'affiliates' => 'Affiliates',
        'kim'        => 'KIM',
        'pictures'   => 'Pictures',
        'collective' => 'The collective and site-wide',
    ];

    /** Items kept per group and kind. */
    public const LIST_CAP = 50;

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var array<string, array{state: string, why: string, matched: int, counts: array<string,int>, items: list<array{kind: string, group: string, label: string, what: string}>, cut: int}> */
    private array $sections = [];

    /** @var array<string, int> how many items each group and kind has had, for the cap */
    private array $listed = [];

    /**
     * @param string $at        when it was made (UTC, ISO 8601)
     * @param array{kind: string, where: ?string, uploaded: ?int} $copy which copy of the
     *        old database it read (WhatItReads' kinds, never an address)
     */
    public function __construct(
        public readonly string $at,
        public readonly array $copy,
        private string $sourceKey = '',
    ) {
        foreach (array_keys(self::SECTIONS) as $name) {
            $this->sections[$name] = self::emptySection(self::NOT_YET);
        }
    }

    public function sourceKey(): string
    {
        return $this->sourceKey;
    }

    public function setSourceKey(string $key): void
    {
        $this->sourceKey = $key;
    }

    /** Marks a section compared (its items come with add()); $matched counts what agreed. */
    public function compared(string $section, int $matched = 0): void
    {
        $this->sections[self::known($section)]['state']    = self::COMPARED;
        $this->sections[$section]['why']                    = '';
        $this->sections[$section]['matched']               += $matched;
    }

    /** Counts more that agreed in a compared section. */
    public function matched(string $section, int $count = 1): void
    {
        $this->sections[self::known($section)]['matched'] += $count;
    }

    /** A section Luster couldn't read, and why. Anything it had found there is dropped. */
    public function unread(string $section, string $why): void
    {
        $unread        = self::emptySection(self::UNREAD);
        $unread['why'] = $why;
        $this->sections[self::known($section)] = $unread;
        foreach (array_keys($this->listed) as $key) {
            if (str_starts_with($key, $section . "\0")) {
                unset($this->listed[$key]);
            }
        }
    }

    /**
     * The sections a Compare covers couldn't be read, all for one reason (it couldn't
     * start). The ones it doesn't cover stay not compared yet.
     *
     * @param list<string> $sections
     */
    public function unreadAll(string $why, array $sections): void
    {
        foreach ($sections as $name) {
            $this->unread($name, $why);
        }
    }

    /** One difference: its kind, the group it's in (a listing, or ''), what it's about and what's different. */
    public function add(string $section, string $kind, string $group, string $label, string $what): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown kind {$kind}");
        }
        $this->sections[self::known($section)]['counts'][$kind]++;
        $key = $section . "\0" . $group . "\0" . $kind;
        $this->listed[$key] = ($this->listed[$key] ?? 0) + 1;
        if ($this->listed[$key] > self::LIST_CAP) {
            $this->sections[$section]['cut']++;
            return;
        }
        $this->sections[$section]['items'][] = ['kind' => $kind, 'group' => $group, 'label' => $label, 'what' => $what];
    }

    /** @return array{state: string, why: string, matched: int, counts: array<string,int>, items: list<array{kind: string, group: string, label: string, what: string}>, cut: int} */
    public function section(string $section): array
    {
        return $this->sections[self::known($section)];
    }

    /** How many differences of $kind there are, in every compared section. */
    public function total(string $kind): int
    {
        return array_sum(array_map(static fn(array $s): int => (int) ($s['counts'][$kind] ?? 0), $this->sections));
    }

    // -----------------------------------------------------------------------
    // Saving and reading
    // -----------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['format' => self::FORMAT, 'at' => $this->at, 'source_key' => $this->sourceKey, 'copy' => $this->copy, 'sections' => $this->sections];
    }

    /**
     * A saved Compare, every field's type checked. A damaged one is refused, never
     * guessed at.
     *
     * @throws ImportFailure "This Compare can't be read."
     */
    public static function fromArray(mixed $data): self
    {
        $bad = new ImportFailure("This Compare can't be read.");
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || !is_string($data['at'] ?? null)
            || !is_string($data['source_key'] ?? null) || !is_array($data['copy'] ?? null) || !is_array($data['sections'] ?? null)) {
            throw $bad;
        }
        $copy = $data['copy'];
        if (!is_string($copy['kind'] ?? null) || !(($copy['where'] ?? null) === null || is_string($copy['where']))
            || !(($copy['uploaded'] ?? null) === null || is_int($copy['uploaded']))) {
            throw $bad;
        }

        $comparison = new self($data['at'], ['kind' => $copy['kind'], 'where' => $copy['where'] ?? null, 'uploaded' => $copy['uploaded'] ?? null], $data['source_key']);
        foreach (array_keys(self::SECTIONS) as $name) {
            $s = $data['sections'][$name] ?? null;
            if ($s === null) {
                continue; // a section added after it was saved: not compared then
            }
            if (!is_array($s) || !in_array($s['state'] ?? null, [self::COMPARED, self::UNREAD, self::NOT_YET], true)
                || !is_string($s['why'] ?? null) || !is_int($s['matched'] ?? null) || !is_int($s['cut'] ?? null)
                || !is_array($s['counts'] ?? null) || !is_array($s['items'] ?? null) || !array_is_list($s['items'])) {
                throw $bad;
            }
            $counts = [];
            foreach (self::KINDS as $kind) {
                if (!is_int($s['counts'][$kind] ?? null) || $s['counts'][$kind] < 0) {
                    throw $bad;
                }
                $counts[$kind] = $s['counts'][$kind];
            }
            $items = [];
            foreach ($s['items'] as $item) {
                if (!is_array($item) || !in_array($item['kind'] ?? null, self::KINDS, true)
                    || !is_string($item['group'] ?? null) || !is_string($item['label'] ?? null) || !is_string($item['what'] ?? null)) {
                    throw $bad;
                }
                $items[] = ['kind' => $item['kind'], 'group' => $item['group'], 'label' => $item['label'], 'what' => $item['what']];
            }
            $comparison->sections[$name] = [
                'state' => $s['state'], 'why' => $s['why'], 'matched' => $s['matched'], 'counts' => $counts, 'items' => $items, 'cut' => $s['cut'],
            ];
        }

        return $comparison;
    }

    /**
     * As JSON, at most $budget bytes: the longest list is halved again and again until
     * it fits, each cut counted in its section's 'cut'. Counts are never cut.
     *
     * @throws ImportFailure when even with every list emptied it doesn't fit
     */
    public function encode(int $budget): string
    {
        $data = $this->toArray();
        $json = (string) json_encode($data, self::JSON);
        for ($pass = 0; strlen($json) > $budget; $pass++) {
            $longest = null;
            foreach ($data['sections'] as $name => $s) {
                if ($s['items'] !== [] && ($longest === null || count($s['items']) > count($data['sections'][$longest]['items']))) {
                    $longest = $name;
                }
            }
            if ($longest === null || $pass > 40) {
                throw new ImportFailure('This Compare is too big to save.');
            }
            $items = $data['sections'][$longest]['items'];
            $keep  = intdiv(count($items), 2);
            $data['sections'][$longest]['items'] = array_slice($items, 0, $keep);
            $data['sections'][$longest]['cut']  += count($items) - $keep;
            $json = (string) json_encode($data, self::JSON);
        }

        return $json;
    }

    /**
     * The Compare as plain text, for the report download.
     *
     * @return list<string>
     */
    public function textLines(string $dateFormat = 'j M Y', string $timeFormat = 'H:i'): array
    {
        $at    = strtotime($this->at);
        $reads = WhatItReads::describe($this->copy + ['zip' => false, 'zip_at' => null], $dateFormat, $timeFormat)['reads'];
        $lines = [
            'Compare with Fanatically' . ($at !== false ? ', ' . date($dateFormat, $at) . ' ' . date($timeFormat, $at) : ''),
            'It read ' . $reads . '.',
            'Source ID: ' . ($this->sourceKey !== '' ? $this->sourceKey : '(none)'),
        ];
        foreach (self::SECTIONS as $name => $title) {
            $s = $this->sections[$name];
            $lines[] = '';
            $lines[] = $title . ': ' . self::stateWords($s);
            foreach ($s['items'] as $item) {
                $lines[] = '  [' . self::kindWords($item['kind']) . '] ' . ($item['group'] !== '' ? $item['group'] . ': ' : '') . $item['label'] . ': ' . $item['what'];
            }
            if ($s['cut'] > 0) {
                $lines[] = "  and {$s['cut']} more weren't saved";
            }
        }

        return $lines;
    }

    /** A section's state in words, with its counts when it was compared. */
    public static function stateWords(array $section): string
    {
        return match ($section['state']) {
            self::UNREAD  => "couldn't be read (" . $section['why'] . ')',
            self::NOT_YET => "not compared yet (Luster doesn't compare this part yet)",
            default       => sprintf(
                '%d agree; %d to check, %d unknown, %d expected',
                $section['matched'], $section['counts'][self::CHECK], $section['counts'][self::UNKNOWN], $section['counts'][self::EXPECTED],
            ),
        };
    }

    public static function kindWords(string $kind): string
    {
        return match ($kind) {
            self::CHECK    => 'Check this',
            self::UNKNOWN  => 'Unknown',
            default        => 'Expected',
        };
    }

    /** @return array{state: string, why: string, matched: int, counts: array<string,int>, items: list<array>, cut: int} */
    private static function emptySection(string $state): array
    {
        return ['state' => $state, 'why' => '', 'matched' => 0, 'counts' => array_fill_keys(self::KINDS, 0), 'items' => [], 'cut' => 0];
    }

    private static function known(string $section): string
    {
        if (!isset(self::SECTIONS[$section])) {
            throw new \InvalidArgumentException("Unknown section {$section}");
        }
        return $section;
    }
}
