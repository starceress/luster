<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The report.txt in the template import's "Download everything" ZIP: what the
 report page says about every file in the owner's ZIP, as plain text, to keep
 after the page's hour runs out.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Writes report.txt from the report's own lines (TemplateRescueGroups), in the
 * page's order and words: what came over and where, what wasn't saved, the
 * listings kept looking the way they did, what was ready but not picked, what was
 * waiting, what's left to copy by hand and why, what Fanatically never used, its
 * untouched defaults, what Luster couldn't read, and the addresses in the owner's
 * templates. Paths are written in full.
 *
 * It's written a line at a time, with a budget checked as it grows: past it, the
 * text stops with a line saying the rest is on the report page. The preview's own
 * budget keeps a real report well under it; this is a backstop.
 */
final class TemplateRescueReportText
{
    private string $text = '';
    private bool $full = false;

    /**
     * @param array<int, array<string, mixed>>    $rows         the preview's rows, by row number
     * @param list<array<string, mixed>>          $rejected     the files that couldn't be read
     * @param list<array<string, mixed>>          $lines        TemplateRescueGroups::lines(), with the import's record
     * @param array<string, array<string, mixed>> $destinations each with its 'label' and 'blocked'
     * @param array<string, mixed>                $imported     the import's record
     * @param array<string, string>               $pageNames    a joined file's page, in words, by its part
     */
    private function __construct(
        private readonly array $rows,
        private readonly array $rejected,
        private readonly array $lines,
        private readonly array $destinations,
        private readonly array $imported,
        private readonly array $pageNames,
        private readonly int $budget,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>>    $rows
     * @param list<array<string, mixed>>          $rejected
     * @param list<array<string, mixed>>          $lines
     * @param array<string, array<string, mixed>> $destinations
     * @param array<string, mixed>                $imported
     * @param array<string, string>               $pageNames
     */
    public static function write(array $rows, array $rejected, array $lines, array $destinations, array $imported, array $pageNames, int $budget): string
    {
        $report = new self($rows, $rejected, $lines, $destinations, $imported, $pageNames, $budget);
        $report->all();

        return $report->text;
    }

    private function all(): void
    {
        $this->say('What happened to every file in your Fanatically ZIP');
        $this->say('');
        $this->say('Luster kept this report for an hour after your import. This copy is yours to keep.');
        $this->say('Each file left to copy by hand is in this download too, at its path in your ZIP,');
        $this->say('exactly as you wrote it. Files Luster couldn\'t read aren\'t: they\'re still in your ZIP.');

        $atPlace = [];
        $byGroup = [];
        foreach ($this->lines as $line) {
            if ($line['dest'] !== null) {
                $atPlace[$line['group']][] = $line;
            } else {
                $byGroup[$line['group']][] = $line;
            }
        }

        $this->heading('Imported');
        foreach ([TemplateRescueGroups::IMPORTED, TemplateRescueGroups::SKIPPED] as $group) {
            foreach ($atPlace[$group] ?? [] as $line) {
                $t = $this->lineRow($line);
                $this->say($this->placeLabel($line));
                $this->say('    from ' . $this->where($t));
                if ($group === TemplateRescueGroups::SKIPPED) {
                    $this->say('    Not saved: it came out the same as the Global Template you imported, and this listing had no template of its own, so it shows that one.');
                }
                $this->hint((string) ($t['made_of'] ?? ''));
            }
        }
        foreach ((array) ($this->imported['pinned'] ?? []) as $label) {
            $this->say('Kept ' . $label . ' looking the way it did, with a template of its own.');
        }

        $this->section('Ready, not imported', 'These could have come over, but weren\'t picked. Upload the ZIP again to import them.', $atPlace[TemplateRescueGroups::READY] ?? [], function (array $line): void {
            $t = $this->lineRow($line);
            $this->say($this->placeLabel($line));
            $this->say('    from ' . $this->where($t));
            $taken = $this->imported['saved'][(string) $line['dest']]['row'] ?? $this->imported['skipped'][(string) $line['dest']]['row'] ?? null;
            if ($taken !== null && isset($this->rows[(int) $taken])) {
                $this->say('    You picked ' . $this->rows[(int) $taken]['source_path'] . ' here instead.');
            }
            $this->hint((string) ($t['made_of'] ?? ''));
        });

        $this->section('Global Templates waiting for their folders', 'These couldn\'t be picked, because a fanlisting folder with its own version of them wasn\'t matched to a listing.', $atPlace[TemplateRescueGroups::WAITING] ?? [], function (array $line): void {
            $this->say($this->placeLabel($line));
            $this->say('    from ' . $this->where($this->lineRow($line)));
            $this->hint((string) ($this->destinations[(string) $line['dest']]['blocked'] ?? ''));
        });

        $this->section('Not matched to a listing', 'These come from fanlisting folders that weren\'t matched to a Luster listing, so they had nowhere to go. Upload the ZIP again and match their folders to import them.', $byGroup[TemplateRescueGroups::WAITING] ?? [], function (array $line): void {
            $t = $this->lineRow($line);
            $this->say($this->where($t));
            if (($t['dest'] ?? null) === 'success_template') {
                $this->say('    Its place\'s Success Message (the thank-you messages after a form is sent).');
            }
        });

        $this->section('Copy by hand', 'Luster can\'t bring these over by itself. Use each as a starting point when you write your Luster template.', $byGroup[TemplateRescueGroups::COPY] ?? [], function (array $line): void {
            $t = $this->lineRow($line);
            $this->say($this->where($t));
            if ($line['via'] !== null) {
                $this->say('    ' . $this->copyReason($line));
                return;
            }
            if (($t['dest'] ?? null) === 'success_template') {
                $this->say('    Its place\'s Success Message (the thank-you messages after a form is sent).');
            }
            $this->say('    ' . $this->copyReason($line));
            $this->hint((string) ($t['made_of'] ?? ''));
            $this->hint((string) ($t['success_note'] ?? ''));
            $tokens = (array) ($t['unmapped_tokens'] ?? []);
            $count  = (int) ($t['unmapped_count'] ?? count($tokens));
            if ($count > 0) {
                $this->say('    Tokens Luster has no match for: ' . implode(', ', $tokens) . ($count > count($tokens) ? ' and ' . ($count - count($tokens)) . ' more' : '') . '.');
            }
        });

        $this->section('Fanatically didn\'t use these', 'Fanatically never showed these files where they are, so there\'s nothing to bring over or copy.', $byGroup[TemplateRescueGroups::UNUSED] ?? [], function (array $line): void {
            if ($line['rejected'] !== null) {
                $entry = $this->rejected[(int) $line['rejected']];
                $this->say((string) ($entry['path'] ?? ''));
                $this->say('    ' . (string) ($entry['note'] ?? 'Fanatically never used this file where it is.'));
                $this->say('    Luster couldn\'t read it either: ' . (string) ($entry['reason'] ?? ''));
                return;
            }
            $t = $this->rows[(int) $line['row']];
            $this->say($this->where($t));
            $this->say('    ' . (string) ($t['manual_only_reason'] ?? 'No page it\'s part of ever drew it, so it doesn\'t change anything.'));
        });

        $stock = [];
        foreach ($byGroup[TemplateRescueGroups::STOCK] ?? [] as $line) {
            if (!empty($this->rows[(int) $line['row']]['stock'])) {
                $stock[(int) $line['row']] = $line;
            }
        }
        $this->section('Fanatically\'s own defaults', 'You didn\'t change these from Fanatically\'s own text, so Luster keeps its own defaults for them instead.', array_values($stock), function (array $line): void {
            $this->say($this->where($this->rows[(int) $line['row']]));
        });

        $this->section('Files Luster couldn\'t read', 'These look like Fanatically templates, but Luster couldn\'t read them safely. Nothing from them came over, and they\'re still in your ZIP.', $byGroup[TemplateRescueGroups::UNREADABLE] ?? [], function (array $line): void {
            $entry = $this->rejected[(int) $line['rejected']];
            $this->say((string) ($entry['path'] ?? ''));
            $this->say('    ' . (string) ($entry['reason'] ?? ''));
        });

        $withAddresses = array_values(array_filter($this->rows, static fn(array $t): bool => (int) ($t['address_count'] ?? 0) > 0));
        $this->section('Addresses in your templates', 'When you take down your old Fanatically install, keep the files these point at, or change the addresses.', $withAddresses, function (array $t): void {
            $this->say($this->where($t));
            foreach ((array) ($t['addresses'] ?? []) as $address) {
                $marks = array_filter([!empty($address['folder']) ? 'in your Fanatically folder' : null, !empty($address['relative']) ? 'relative' : null]);
                $this->say('    ' . (string) ($address['address'] ?? '') . ($marks === [] ? '' : '  (' . implode(', ', $marks) . ')'));
            }
            $more = (int) $t['address_count'] - count((array) ($t['addresses'] ?? []));
            if ($more > 0) {
                $this->say('    ...and ' . $more . ' more' . (!empty($t['addresses_cut']) ? ', not listed because your ZIP has so many. They\'re in the file itself.' : '.'));
            }
        });
    }

    /**
     * A section: its heading, what it means, and each of its items, if it has any.
     *
     * @param list<array<string, mixed>> $items
     */
    private function section(string $heading, string $about, array $items, callable $each): void
    {
        if ($items === []) {
            return;
        }
        $this->heading($heading);
        $this->say($about);
        $this->say('');
        foreach ($items as $item) {
            if ($this->full) {
                return;
            }
            $each($item);
        }
    }

    private function heading(string $heading): void
    {
        $this->say('');
        $this->say($heading);
        $this->say(str_repeat('-', strlen($heading)));
    }

    private function hint(string $words): void
    {
        if ($words !== '') {
            $this->say('    ' . $words);
        }
    }

    /** One line, while the budget lasts. The first that won't fit ends the text with a note. */
    private function say(string $line): void
    {
        if ($this->full) {
            return;
        }
        $end  = "\n...\nThe rest didn't fit in this file. It's on the report page while it lasts.\n";
        $line = $line . "\n";
        if (strlen($this->text) + strlen($line) + strlen($end) > $this->budget) {
            $this->text .= $end;
            $this->full  = true;
            return;
        }
        $this->text .= $line;
    }

    /**
     * Why a line left to copy by hand can't come over, in one sentence: for a file
     * joined into a page, which page and why that page can't; else the file's own
     * reason. With $saved (the history row's copy, items()), a file Luster couldn't
     * read is named safely (rejectedLabel()).
     *
     * @param array<string, mixed> $line
     */
    private function copyReason(array $line, bool $saved = false): string
    {
        $via = $line['via'];
        if ($via !== null) {
            $page = $this->pageNames[(string) $via['part']] ?? 'page';
            if ($via['row'] === null) {
                $path = (string) ($this->rejected[(int) $via['rejected']]['path'] ?? '');
                return 'Your ' . $page . ' in ' . ($saved ? self::rejectedLabel($path) : $path) . ' may use it, but Luster couldn\'t read that page.';
            }
            $carrier = $this->rows[(int) $via['row']];
            $part    = TemplateRescueGroups::part($carrier, (string) $via['part']);
            $why     = match (true) {
                !empty($part['manual_only_reason']) => ': ' . $part['manual_only_reason'],
                !empty($part['contains_php'])       => ': it has PHP in it.',
                default                             => '.',
            };
            return 'Part of your ' . $page . ' in ' . $carrier['source_path'] . ', which can\'t come over' . $why;
        }

        $t = $this->lineRow($line);
        return match (true) {
            !empty($t['manual_only_reason'])         => (string) $t['manual_only_reason'],
            !empty($t['contains_php'])               => 'It has PHP in it.',
            ($t['target_template_key'] ?? null) === null => 'Luster has no template for it.',
            !empty($t['unsupported_structure'])      => 'Its structure is one Luster\'s template can\'t take.',
            default                                  => 'Preview only.',
        };
    }

    /**
     * What a template import's history row keeps of this report
     * (ImportController::templateApply()): each line that wasn't saved or is left to
     * do, as a label and a reason in this report's own words, by group. File names
     * and places only, never a template's text.
     *
     * @param array<int, array<string, mixed>>    $rows
     * @param list<array<string, mixed>>          $rejected
     * @param list<array<string, mixed>>          $lines        TemplateRescueGroups::lines(), with the import's record
     * @param array<string, array<string, mixed>> $destinations each with its 'label' and 'blocked'
     * @param array<string, mixed>                $imported
     * @param array<string, string>               $pageNames
     * @return array{skipped: list<array{label: string, reason: string}>, ready: list<array{label: string, reason: string}>,
     *               waiting: list<array{label: string, reason: string}>, unmatched: list<array{label: string, reason: string}>,
     *               copy: list<array{label: string, reason: string}>, unreadable: list<array{label: string, reason: string}>}
     */
    public static function items(array $rows, array $rejected, array $lines, array $destinations, array $imported, array $pageNames): array
    {
        $report = new self($rows, $rejected, $lines, $destinations, $imported, $pageNames, PHP_INT_MAX);
        $items  = ['skipped' => [], 'ready' => [], 'waiting' => [], 'unmatched' => [], 'copy' => [], 'unreadable' => []];

        foreach ($lines as $line) {
            $atPlace = $line['dest'] !== null;
            switch (true) {
                case $atPlace && $line['group'] === TemplateRescueGroups::SKIPPED:
                    $items['skipped'][] = [
                        'label'  => $report->placeLabel($line),
                        'reason' => 'Not saved: it came out the same as the Global Template you imported, and this listing had no template of its own, so it shows that one.',
                    ];
                    break;
                case $atPlace && $line['group'] === TemplateRescueGroups::READY:
                    $taken = $imported['saved'][(string) $line['dest']]['row'] ?? $imported['skipped'][(string) $line['dest']]['row'] ?? null;
                    $items['ready'][] = [
                        'label'  => $report->placeLabel($line) . ', from ' . $report->where($report->lineRow($line)),
                        'reason' => 'It could have come over, but wasn\'t picked.'
                            . ($taken !== null && isset($rows[(int) $taken]) ? ' You picked ' . $rows[(int) $taken]['source_path'] . ' here instead.' : ''),
                    ];
                    break;
                case $atPlace && $line['group'] === TemplateRescueGroups::WAITING:
                    $blocked = (string) ($destinations[(string) $line['dest']]['blocked'] ?? '');
                    $items['waiting'][] = [
                        'label'  => $report->placeLabel($line) . ', from ' . $report->where($report->lineRow($line)),
                        'reason' => $blocked !== '' ? $blocked : 'It waited for a fanlisting folder with its own version of it to be matched to a listing.',
                    ];
                    break;
                case !$atPlace && $line['group'] === TemplateRescueGroups::WAITING:
                    $items['unmatched'][] = [
                        'label'  => $report->where($report->lineRow($line)),
                        'reason' => 'Its fanlisting folder wasn\'t matched to a Luster listing, so it had nowhere to go.',
                    ];
                    break;
                case !$atPlace && $line['group'] === TemplateRescueGroups::COPY:
                    $items['copy'][] = ['label' => $report->where($report->lineRow($line)), 'reason' => $report->copyReason($line, true)];
                    break;
                case !$atPlace && $line['group'] === TemplateRescueGroups::UNREADABLE:
                    $entry = $rejected[(int) $line['rejected']] ?? [];
                    $items['unreadable'][] = ['label' => self::rejectedLabel((string) ($entry['path'] ?? '')), 'reason' => (string) ($entry['reason'] ?? '')];
                    break;
            }
        }

        return $items;
    }

    /**
     * A file Luster couldn't read, named for a report that's kept. A name the ZIP
     * reader calls safe (ZipTemplateReader::unsafeReason(): relative, no "..", no
     * backslash, no hidden part) is shown as it is. Any other, a full server path, a
     * Windows drive, a network share, an address, a name that climbs out, is just its
     * file name: "…/join.php". An address's or a share's host (what follows "//") is
     * never a part of it. The reader only ever refuses names that end in a template's
     * file (templates/....php and the like), so there's always one; a name with
     * nothing left to show, or a colon or "@" in its last part, isn't shown at all.
     */
    private static function rejectedLabel(string $path): string
    {
        if (ZipTemplateReader::unsafeReason($path) === null) {
            return $path;
        }
        $slashed = (string) preg_replace('~^(?:[A-Za-z][A-Za-z0-9+.-]*:)?//[^/]*~', '', str_replace('\\', '/', $path));
        $parts   = array_values(array_filter(explode('/', $slashed), static fn(string $part): bool => !in_array($part, ['', '.', '..'], true)));
        $last    = $parts === [] ? '' : $parts[count($parts) - 1];

        return $last === '' || str_contains($last, ':') || str_contains($last, '@')
            ? 'a file whose name Luster doesn\'t show'
            : "\u{2026}/" . $last;
    }

    /** A file, by its full path, and where it is. */
    private function where(array $t): string
    {
        $level = (string) ($t['level'] ?? '');
        $where = match ($level) {
            ZipTemplateReader::LEVEL_LISTING    => (!empty($t['known']) ? 'listing folder ' : 'folder ') . (($t['folder'] ?? '') === '' ? '(top of the ZIP)' : (string) $t['folder']),
            ZipTemplateReader::LEVEL_COLLECTIVE => 'collective version of ' . (string) ($t['kind'] ?? ''),
            default                             => 'site-wide',
        };

        return (string) ($t['source_path'] ?? '') . '  (' . $where . ')';
    }

    /** A place as the import named it, else as it's named now. */
    private function placeLabel(array $line): string
    {
        $dest = (string) $line['dest'];

        return (string) ($this->imported['saved'][$dest]['label'] ?? $this->imported['skipped'][$dest]['label'] ?? $this->destinations[$dest]['label'] ?? $dest);
    }

    /**
     * A line's row as the page shows it: its part's own fields over the file's
     * (the page's $lineRow), with what a Success Message was made from.
     *
     * @return array<string, mixed>
     */
    private function lineRow(array $line): array
    {
        $t    = $this->rows[(int) $line['row']];
        $part = $line['part'];
        if ($part === 'success') {
            return ['dest' => 'success_template', 'success_note' => null, 'made_of' => $this->successMadeOf($t)] + (array) $t['success'] + $t;
        }
        if ($part !== null && $part !== '') {
            return ['dest' => (string) $part] + (array) ($t['outputs'][$part] ?? []) + $t;
        }

        return $t;
    }

    /** What a place's Success Message was made from, in words, by full path. */
    private function successMadeOf(array $carrier): string
    {
        $names = [];
        foreach ((array) ($carrier['success']['components'] ?? []) as $c) {
            $ref   = (string) ($c['file'] ?? '');
            $isRef = preg_match('/^[er]\d+$/', $ref) === 1;
            $file  = !$isRef ? [] : (array) ($ref[0] === 'r' ? ($this->rejected[(int) substr($ref, 1)] ?? []) : ($this->rows[(int) substr($ref, 1)] ?? []));
            $path  = (string) ($file['source_path'] ?? $file['path'] ?? $ref);
            $names[] = match (true) {
                $isRef && $ref[0] === 'r' => $path . ', which Luster couldn\'t read',
                !empty($c['default'])     => 'Fanatically\'s default ' . $path,
                default                   => 'your ' . $path,
            };
        }
        $last = array_pop($names);

        return $last === null ? '' : 'Made from the thank-you messages in ' . ($names === [] ? $last : implode(', ', $names) . ' and ' . $last) . '.';
    }
}
