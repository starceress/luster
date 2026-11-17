<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Sorts a Fanatically template upload's files into what happens to each of them:
 the lines the preview lists under its import form, and the report after the
 import. Both draw from here, so they can't disagree.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * One line per outcome, each in exactly one group.
 *
 * A row's part is the row itself (''), one of its outputs (a list page's file can
 * carry two pages, by their template key), or its 'success' (a form page's file can
 * carry its place's Success Message). An importable part can go to several places,
 * each picked on its own, so a part with destinations has one line per destination
 * and a part with none has one line.
 *
 * A file joined into another file's page (an affiliate-item.php, a list page's item
 * file) has no part of its own. It follows every page that draws it ('joined_pages'),
 * page by page: named on that page's lines (its 'components') where the page can come
 * over, and listed to copy by hand for each page that can't. A site-wide
 * affiliate-item.php is drawn by its own page and by each folder's and the collective
 * page with no item of their own; a page Luster couldn't read might draw it too. One
 * no page ever drew is listed as unused. A joined file that's Fanatically's untouched
 * default is listed with the defaults.
 *
 * Every line names the files it's about by reference: 'e' and a row number, or 'r'
 * and a place in the files that couldn't be read. So a test can check that every
 * part at every destination is in exactly one line, and every file in at least one.
 */
final class TemplateRescueGroups
{
    /** Came over, at this destination (the report only). */
    public const IMPORTED = 'imported';

    /**
     * Picked, but not saved: it came out the same as the Global Template saved with
     * it, and its listing had no template of its own (the report only).
     */
    public const SKIPPED = 'skipped';

    /** Can come over, at this destination: the import form lists these, and the report the ones not picked. */
    public const READY = 'ready';

    /** Could come over, but its folder isn't matched, or its Global Template still waits for folders. */
    public const WAITING = 'waiting';

    /** Can't come over: the reason is on the row (or its part). */
    public const COPY = 'copy';

    /** Fanatically never used this file where it is. */
    public const UNUSED = 'unused';

    /** Fanatically's untouched default: Luster keeps its own. */
    public const STOCK = 'stock';

    /** Luster couldn't read it. */
    public const UNREADABLE = 'unreadable';

    /** The two places a row's Success Message part can go: a listing's own, and the Global Template. */
    private const SUCCESS_KEYS = ['success_template', 'listing_default_success_template'];

    /**
     * @param array<int, array<string, mixed>> $rows         the preview's rows, by row number
     * @param list<array<string, mixed>>       $rejected     the files that couldn't be read
     * @param array<string, array<string, mixed>> $destinations every destination, with its 'key',
     *        its 'candidates' (row numbers) and 'blocked' (null, or why a Global Template waits)
     * @param ?array<string, mixed> $imported     the import's record, for the report: 'saved' and
     *        'skipped', each destination id => its row ('row'). Null on the preview.
     * @return list<array{group: string, row: ?int, rejected: ?int, part: ?string, dest: ?string, via: ?array{row: ?int, rejected: ?int, part: string}, files: list<string>}>
     *         'part' is null for a joined file's own line, and 'via' says which page it's for: a
     *         row's part, or ('rejected') a page Luster couldn't read
     */
    public static function lines(array $rows, array $rejected, array $destinations, ?array $imported = null): array
    {
        $paths = self::refsByPath($rows, $rejected);

        // Which destinations each part was offered for.
        $offered = [];
        foreach ($destinations as $id => $dest) {
            foreach ((array) ($dest['candidates'] ?? []) as $rowId) {
                $row = $rows[(int) $rowId] ?? null;
                if ($row !== null) {
                    $offered[(int) $rowId][self::partFor($row, (string) $dest['key'])][] = (string) $id;
                }
            }
        }

        $lines = [];
        foreach ($rows as $rowId => $row) {
            $rowId = (int) $rowId;
            foreach (self::partsOf($row) as $part) {
                $files = self::filesOf($row, $part, $paths);
                $dests = $offered[$rowId][$part] ?? [];
                foreach ($dests as $destId) {
                    $lines[] = self::line(self::outcome($rowId, $destId, $destinations, $imported), $rowId, null, $part, $destId, null, $files);
                }
                if ($dests === []) {
                    $lines[] = self::line(self::stateOf($row, $part), $rowId, null, $part, null, null, $files);
                }
            }
            if (self::partsOf($row) === []) {
                foreach (self::joinedLines($rowId, $row, $rows) as $line) {
                    $lines[] = $line;
                }
            }
        }

        foreach ($rejected as $i => $entry) {
            $lines[] = self::line(!empty($entry['unused']) ? self::UNUSED : self::UNREADABLE, null, (int) $i, null, null, null, ['r' . (int) $i]);
        }

        return $lines;
    }

    /**
     * What happened to a part at a destination it could go to. On the preview: ready,
     * or waiting while its Global Template waits for its folders. On the report: the
     * row the import saved there came over (or was skipped, as the same as the
     * Global Template saved with it), and any other is ready, not imported.
     *
     * @param array<string, array<string, mixed>> $destinations
     * @param ?array<string, mixed>               $imported
     */
    private static function outcome(int $rowId, string $destId, array $destinations, ?array $imported): string
    {
        $at = static fn(string $what): ?int => isset($imported[$what][$destId]['row']) ? (int) $imported[$what][$destId]['row'] : null;

        return match (true) {
            $imported !== null && $at('saved') === $rowId           => self::IMPORTED,
            $imported !== null && $at('skipped') === $rowId         => self::SKIPPED,
            ($destinations[$destId]['blocked'] ?? null) !== null    => self::WAITING,
            default                                                 => self::READY,
        };
    }

    /**
     * Which part of a row goes to a destination with this key: its Success Message,
     * one of its outputs, or the row itself (''). The import picks it the same way.
     *
     * @param array<string, mixed> $row
     */
    public static function partFor(array $row, string $destKey): string
    {
        if (in_array($destKey, self::SUCCESS_KEYS, true) && isset($row['success'])) {
            return 'success';
        }
        if (isset($row['outputs'][$destKey])) {
            return $destKey;
        }

        return '';
    }

    /**
     * A row's parts: each output, or else the row itself unless it's only joined
     * into another file's page; and its Success Message.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public static function partsOf(array $row): array
    {
        $parts = [];
        if (isset($row['outputs'])) {
            foreach (array_keys((array) $row['outputs']) as $key) {
                $parts[] = (string) $key;
            }
        } elseif (!isset($row['joined_to'])) {
            $parts[] = '';
        }
        if (isset($row['success'])) {
            $parts[] = 'success';
        }

        return $parts;
    }

    /**
     * One part of a row, as its fields.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function part(array $row, string $part): array
    {
        return match (true) {
            $part === ''        => $row,
            $part === 'success' => (array) ($row['success'] ?? []),
            default             => (array) ($row['outputs'][$part] ?? []),
        };
    }

    /**
     * What a part with nowhere to go is: waiting for its folder, copy by hand,
     * unused, or a default.
     *
     * @param array<string, mixed> $row
     */
    private static function stateOf(array $row, string $part): string
    {
        $fields = self::part($row, $part);

        return match (true) {
            !empty($fields['importable'])                      => ($row['level'] ?? '') === ZipTemplateReader::LEVEL_LISTING ? self::WAITING : self::COPY,
            !empty($fields['stock'])                           => self::STOCK,
            $part === '' && !empty($row['unused'])             => self::UNUSED,
            default                                            => self::COPY,
        };
    }

    /**
     * A joined file's own lines: to copy by hand for each page that draws it and
     * can't come over (one Luster couldn't read might draw it), unused when no page
     * ever drew it, and with the defaults when it's Fanatically's own and has no other
     * line. Where a page can come over, it has none for it: it's named on that page's
     * lines.
     *
     * @param array<string, mixed>             $row
     * @param array<int, array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function joinedLines(int $rowId, array $row, array $rows): array
    {
        $path  = (string) ($row['source_path'] ?? '');
        $lines = [];
        $drawn = false;
        foreach ((array) ($row['joined_pages'] ?? []) as $page) {
            $via = [
                'row'      => isset($page['row']) ? (int) $page['row'] : null,
                'rejected' => isset($page['rejected']) ? (int) $page['rejected'] : null,
                'part'     => (string) ($page['part'] ?? ''),
            ];
            if ($via['row'] !== null) {
                $carrier = $rows[$via['row']] ?? null;
                if ($carrier === null) {
                    continue;
                }
                $fields = self::part($carrier, $via['part']);
                if (!self::usedIn($fields, $path)) {
                    continue;
                }
                $cant = empty($fields['importable']) && empty($fields['stock']);
            } elseif ($via['rejected'] !== null) {
                // Luster couldn't read the page, so it can't tell: it might draw it.
                $cant = true;
            } else {
                continue;
            }
            $drawn = true;
            if ($cant && empty($row['stock'])) {
                $lines[] = self::line(self::COPY, $rowId, null, null, null, $via, ['e' . $rowId]);
            }
        }
        if ($lines !== []) {
            return $lines;
        }
        if (!empty($row['stock'])) {
            return [self::line(self::STOCK, $rowId, null, null, null, null, ['e' . $rowId])];
        }
        if (!$drawn) {
            return [self::line(self::UNUSED, $rowId, null, null, null, null, ['e' . $rowId])];
        }

        return [];
    }

    /**
     * Whether a carrier's part drew this file: it's one of its components, and not
     * one the page never used (an affiliates page showing a plain list of links).
     *
     * @param array<string, mixed> $fields
     */
    private static function usedIn(array $fields, string $path): bool
    {
        foreach ((array) ($fields['components'] ?? []) as $component) {
            if ((string) ($component['path'] ?? '') === $path) {
                return ($component['used'] ?? true) !== false;
            }
        }

        return false;
    }

    /**
     * The files a part's line is about: the row's own, and every file the part is
     * made of (by reference, or by path for the affiliates and list pages).
     *
     * @param array<string, mixed>  $row
     * @param array<string, string> $paths path => reference
     * @return list<string>
     */
    private static function filesOf(array $row, string $part, array $paths): array
    {
        $files = ['e' . (int) ($row['id'] ?? -1)];
        foreach ((array) (self::part($row, $part)['components'] ?? []) as $component) {
            if (($component['used'] ?? true) === false) {
                continue;
            }
            $ref = isset($component['file']) ? (string) $component['file'] : ($paths[(string) ($component['path'] ?? '')] ?? null);
            if ($ref !== null && !in_array($ref, $files, true)) {
                $files[] = $ref;
            }
        }

        return $files;
    }

    /**
     * Each file's reference by its path: paths are unique in one upload (two that
     * differ only in capitals are both refused).
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<array<string, mixed>>       $rejected
     * @return array<string, string>
     */
    private static function refsByPath(array $rows, array $rejected): array
    {
        $paths = [];
        foreach ($rows as $rowId => $row) {
            $paths[(string) ($row['source_path'] ?? '')] = 'e' . (int) $rowId;
        }
        foreach ($rejected as $i => $entry) {
            $paths[(string) ($entry['path'] ?? '')] ??= 'r' . (int) $i;
        }

        return $paths;
    }

    /**
     * @param ?array{row: ?int, rejected: ?int, part: string} $via
     * @param list<string>                                     $files
     * @return array{group: string, row: ?int, rejected: ?int, part: ?string, dest: ?string, via: ?array{row: ?int, rejected: ?int, part: string}, files: list<string>}
     */
    private static function line(string $group, ?int $row, ?int $rejected, ?string $part, ?string $dest, ?array $via, array $files): array
    {
        return ['group' => $group, 'row' => $row, 'rejected' => $rejected, 'part' => $part, 'dest' => $dest, 'via' => $via, 'files' => $files];
    }
}
