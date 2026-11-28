<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Immutable value object returned by ImportSourceInterface::run()
 after an import completes. Holds per-data-type counts of rows
 imported, skipped, and errored, plus a separate image-row tally.
 Also provides a toText() method that produces a plain-text
 report the user can download from the result page, and
 toArray()/fromArray(), the shape a saved report keeps it in.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Full result report returned by ImportSourceInterface::run() after an import completes.
 *
 * Holds per-data-type row counts (imported, skipped, errors) and a separate
 * image-migration tally. toText() produces a plain-text report the admin can
 * download from the wizard's result page.
 *
 * toArray() and fromArray() are how a saved report keeps it (ImportReport, which
 * the history table holds as JSON). fromArray() checks the type of everything it
 * reads and refuses a damaged report rather than guess. Only the keys listed in
 * the constructor's docblock are kept: a step's own working keys (an importer's
 * image_copied and the like) don't survive the trip, and nothing shows them.
 */
final class ImportResult
{
    /**
     * What to do about the codes in a row's missing_images, after "To get their images:".
     * Shown on the result page and in the report; only the CodeSort importer lists them.
     */
    public const MISSING_IMAGES_ADVICE = 'delete these codes on each listing\'s Codes page (you can tick several '
        . 'and delete them together), then run the import again with a working image path, web address or ZIP. '
        . 'They\'ll come back as new codes, with their images. Deleting a code also removes anything you changed '
        . 'on it in Luster since the import — such as a name you gave it, its categories or its place in the '
        . 'order. The new copy has only what CodeSort has.';

    /** $stop: the importer refused before writing anything (a missing table, an unusable Source ID). */
    public const REFUSED = 'refused';

    /** $stop: the importer stopped partway (a lost run lock, a save it couldn't undo). */
    public const STOPPED = 'stopped';

    /** What fromArray() says about a report it can't trust. */
    public const UNREADABLE = "This report can't be read.";

    /** A listing map entry's outcome (see $listingMap). */
    public const LISTING_OUTCOMES = ['new', 'updated', 'kept', 'not_imported'];

    /** What the Fanatically importer can say about its database's own version stamp ($sourceInfo['fanatically_version']['state']). */
    public const VERSION_STATES = ['stamped', 'none', 'unreadable'];

    /** What the Fanatically importer can say about each optional part ($sourceInfo['parts']). */
    public const PART_STATES = ['present', 'absent', 'unreadable'];

    /** A data row's lists, which a saved report may cut to fit (ImportReport). */
    public const ROW_LISTS = ['warnings', 'errors', 'skipped_items', 'missing_images'];

    /** An image row's lists, which a saved report may cut to fit (ImportReport). */
    public const IMAGE_ROW_LISTS = ['errors', 'missing_images', 'replaced_images'];

    /**
     * A row may also have missing_images (string[]): codes that were imported or matched
     * but have no image file, one label each, e.g. "Moonlight: moon-a.png (code #41)".
     *
     * A row may also split its numbers four ways (the Fanatically importer's rows do):
     * created, updated, unchanged and not_imported (ints). Then imported is created +
     * updated and skipped is unchanged + not_imported, so the totals read the same.
     *
     * A row read back from a saved report may also have cut (array<string,int>): how
     * many items of each of its lists weren't saved (see ImportReport). Its counts are
     * never cut.
     *
     * @param list<array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],skipped_items:array<array{label:string,reason:string}>}> $rows
     * An image row may also have missing_images (string[]): each picture that wasn't
     * copied and why, e.g. "Listing 'Moon': images/listings/moon.png wasn't found in the ZIP",
     * with missing_advice (string), what to do about them (the Fanatically importer's rows),
     * which also have already and kept (ints: pictures that didn't need copying) and
     * replaced_images (string[]: each record whose different picture Overwrite replaced).
     *
     * @param list<array{type:string,copied:int,skipped:int,errors:string[],missing_images?:string[],missing_advice?:string}> $imageRows
     * @param float  $duration  Elapsed seconds
     * @param string|null $stop  self::REFUSED, self::STOPPED, or null for an import that ran to its end
     * @param array<string,mixed> $sourceInfo What the importer found out about its source, for the
     *        report's header: source_key (string, the Source ID it worked under; Fanatically,
     *        Listing Admin, CodeSort), and for Fanatically fanatically_version
     *        (array{state: 'stamped'|'none'|'unreadable', value: string}: what its database
     *        says last upgraded it) and parts (array<string, 'present'|'absent'|'unreadable'>:
     *        the optional parts Luster looked for)
     * @param list<array{id:int,title:string,luster_id:int|null,outcome:string,reason:string}> $listingMap
     *        Fanatically: each listing it read, in its own order, the Luster listing it went to
     *        and what happened to it (new, updated, kept or not_imported, with why)
     * @param int $listingMapCut How many listing map entries a saved report left out
     */
    public function __construct(
        public readonly array   $rows,
        public readonly array   $imageRows,
        public readonly float   $duration,
        public readonly string  $schemaVariant,
        public readonly ?string $stop = null,
        public readonly array   $sourceInfo = [],
        public readonly array   $listingMap = [],
        public readonly int     $listingMapCut = 0,
    ) {}

    /**
     * Returns the total number of records successfully inserted across all data types.
     */
    public function totalImported(): int
    {
        return (int) array_sum(array_column($this->rows, 'imported'));
    }

    /**
     * Returns the total number of records skipped (conflict strategy or gate) across all data types.
     */
    public function totalSkipped(): int
    {
        return (int) array_sum(array_column($this->rows, 'skipped'));
    }

    /**
     * Returns the total number of image files successfully copied or fetched.
     */
    public function totalImagesCopied(): int
    {
        return (int) array_sum(array_column($this->imageRows, 'copied'));
    }

    /**
     * Returns the total number of image migrations that failed or were skipped.
     */
    public function totalImagesFailed(): int
    {
        return (int) array_sum(array_column($this->imageRows, 'skipped'));
    }

    /**
     * Returns true if any data row or image row recorded at least one error string.
     */
    public function hasErrors(): bool
    {
        return $this->dataErrors() > 0 || $this->hasPictureErrors();
    }

    /**
     * How many errors the data rows have, pictures left out: what decides whether an
     * import's outcome is "errors" (ImportReport). A row whose errors list was cut
     * counts the ones a saved report left out too.
     */
    public function dataErrors(): int
    {
        $count = 0;
        foreach ($this->rows as $row) {
            $count += count($row['errors'] ?? []) + (int) ($row['cut']['errors'] ?? 0);
        }
        return $count;
    }

    private function hasPictureErrors(): bool
    {
        return $this->pictureErrors() > 0;
    }

    /**
     * How many pictures weren't copied: each image row's skipped count, plus the
     * codes a data row lists as having no image (CodeSort checks each code's image
     * itself). Never a data problem (dataErrors()).
     */
    public function picturesNotCopied(): int
    {
        $count = $this->totalImagesFailed();
        foreach ($this->rows as $row) {
            $count += count($row['missing_images'] ?? []) + (int) ($row['cut']['missing_images'] ?? 0);
        }
        return $count;
    }

    /**
     * How many error lines the image rows have, cut ones included. Most importers
     * write one for each picture they didn't copy, so this is never added to
     * picturesNotCopied(): the result page shows them as the lines they are.
     */
    public function pictureErrors(): int
    {
        $count = 0;
        foreach ($this->imageRows as $row) {
            $count += count($row['errors'] ?? []) + (int) ($row['cut']['errors'] ?? 0);
        }
        return $count;
    }

    /**
     * Returns a plain-text report suitable for download.
     */
    public function toText(): string
    {
        return implode("\n", $this->textLines()) . "\n";
    }

    /**
     * The text report's lines. A saved report (ImportReport::toText()) puts its own
     * header first, so it leaves the title out.
     *
     * @return list<string>
     */
    public function textLines(bool $withTitle = true): array
    {
        $lines   = [];
        if ($withTitle) {
            $lines[] = 'Luster Import Report';
        }
        $lines[] = 'Schema: ' . $this->schemaVariant;
        $lines[] = sprintf('Duration: %.2f seconds', $this->duration);
        $lines[] = str_repeat('-', 60);

        foreach ($this->rows as $row) {
            $line = sprintf(
                '%-30s  imported: %d  skipped: %d',
                $row['type'],
                $row['imported'],
                $row['skipped'],
            );
            if (self::hasFourCounts($row)) {
                $line .= sprintf(
                    '  (new: %d, updated: %d, unchanged: %d, not imported: %d)',
                    $row['created'],
                    $row['updated'],
                    $row['unchanged'],
                    $row['not_imported'],
                );
            }
            $lines[] = $line;
            foreach ($row['warnings'] as $w) {
                $lines[] = '  NOTE: ' . $w;
            }
            $lines = array_merge($lines, self::cutLines($row, 'warnings', 'note'));
            foreach ($row['errors'] as $e) {
                $lines[] = '  ERROR: ' . $e;
            }
            $lines = array_merge($lines, self::cutLines($row, 'errors', 'error'));
            foreach ($row['skipped_items'] ?? [] as $si) {
                $lines[] = '  SKIPPED: ' . $si['label'] . ' — ' . $si['reason'];
            }
            $lines = array_merge($lines, self::cutLines($row, 'skipped_items', 'skipped item'));
            $missingImages = $row['missing_images'] ?? [];
            foreach ($missingImages as $label) {
                $lines[] = '  NO IMAGE: ' . $label;
            }
            $lines = array_merge($lines, self::cutLines($row, 'missing_images', 'code without an image'));
            if ($missingImages !== []) {
                $lines[] = '  To get their images: ' . self::MISSING_IMAGES_ADVICE;
            }
        }

        if (!empty($this->imageRows)) {
            $lines[] = str_repeat('-', 60);
            foreach ($this->imageRows as $row) {
                $lines[] = sprintf(
                    '%-30s  copied: %d  skipped: %d',
                    $row['type'],
                    $row['copied'],
                    $row['skipped'],
                ) . (isset($row['already']) || isset($row['kept'])
                    ? sprintf('  already there: %d  kept: %d', (int) ($row['already'] ?? 0), (int) ($row['kept'] ?? 0))
                    : '');
                foreach ($row['errors'] as $e) {
                    $lines[] = '  ERROR: ' . $e;
                }
                $lines = array_merge($lines, self::cutLines($row, 'errors', 'error'));
                foreach ($row['replaced_images'] ?? [] as $label) {
                    $lines[] = '  REPLACED: ' . $label;
                }
                $lines = array_merge($lines, self::cutLines($row, 'replaced_images', 'replaced picture'));
                $notCopied = $row['missing_images'] ?? [];
                foreach ($notCopied as $label) {
                    $lines[] = '  NOT COPIED: ' . $label;
                }
                $lines = array_merge($lines, self::cutLines($row, 'missing_images', 'picture not copied'));
                if ($notCopied !== [] && ($row['missing_advice'] ?? '') !== '') {
                    $lines[] = '  To get them: ' . $row['missing_advice'];
                }
            }
        }

        if ($this->listingMap !== [] || $this->listingMapCut > 0) {
            $lines[] = str_repeat('-', 60);
            $lines[] = 'Listings';
            foreach ($this->listingMap as $entry) {
                $lines[] = '  ' . self::listingMapLine($entry);
            }
            if ($this->listingMapCut > 0) {
                $lines[] = sprintf("  ... and %d more weren't saved in this report.", $this->listingMapCut);
            }
        }

        $lines[] = str_repeat('-', 60);
        $lines[] = sprintf('Total imported: %d  Total skipped: %d  Images copied: %d',
            $this->totalImported(), $this->totalSkipped(), $this->totalImagesCopied());

        return $lines;
    }

    /**
     * One listing map entry as a line of the text report, e.g. "#4 Moon: new, Luster listing #12".
     *
     * @param array{id:int,title:string,luster_id:int|null,outcome:string,reason:string} $entry
     */
    public static function listingMapLine(array $entry): string
    {
        $what = match ($entry['outcome']) {
            'new'     => 'new',
            'updated' => 'updated',
            'kept'    => 'kept as it was',
            default   => 'not imported',
        };
        $line = '#' . $entry['id'] . ' ' . ($entry['title'] !== '' ? $entry['title'] : '(no title)') . ': ' . $what;
        if ($entry['luster_id'] !== null) {
            $line .= ', Luster listing #' . $entry['luster_id'];
        }
        if ($entry['reason'] !== '') {
            $line .= ' (' . $entry['reason'] . ')';
        }
        return $line;
    }

    /**
     * The text report's line for a list a saved report cut, if this one was.
     *
     * @param array<string,mixed> $row
     * @return list<string>
     */
    private static function cutLines(array $row, string $list, string $what): array
    {
        $cut = (int) ($row['cut'][$list] ?? 0);
        if ($cut <= 0) {
            return [];
        }
        return [sprintf("  ... and %d more %s%s weren't saved in this report.", $cut, $what, $cut === 1 ? '' : 's')];
    }

    /**
     * Whether a row splits its numbers into created, updated, unchanged and not
     * imported (see the constructor).
     *
     * @param array<string,mixed> $row
     */
    public static function hasFourCounts(array $row): bool
    {
        return isset($row['created'], $row['updated'], $row['unchanged'], $row['not_imported']);
    }

    // -----------------------------------------------------------------------
    // A saved report's shape
    // -----------------------------------------------------------------------

    /**
     * This result as plain arrays, strings and numbers, for a saved report
     * (ImportReport). Only the keys the constructor's docblock lists are kept.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $rows = [];
        foreach ($this->rows as $row) {
            $rows[] = self::dataRowToArray($row);
        }
        $imageRows = [];
        foreach ($this->imageRows as $row) {
            $imageRows[] = self::imageRowToArray($row);
        }
        $map = [];
        foreach ($this->listingMap as $entry) {
            $map[] = [
                'id'        => (int) $entry['id'],
                'title'     => (string) $entry['title'],
                'luster_id' => $entry['luster_id'] === null ? null : (int) $entry['luster_id'],
                'outcome'   => (string) $entry['outcome'],
                'reason'    => (string) $entry['reason'],
            ];
        }

        return [
            'rows'            => $rows,
            'image_rows'      => $imageRows,
            'duration'        => $this->duration,
            'schema_variant'  => $this->schemaVariant,
            'stop'            => $this->stop,
            'source_info'     => $this->sourceInfo,
            'listing_map'     => $map,
            'listing_map_cut' => $this->listingMapCut,
        ];
    }

    /**
     * Reads back what toArray() made. Every value has to have the type toArray()
     * gives it; anything else means the report was damaged, and this refuses it
     * (ImportFailure with UNREADABLE) instead of guessing. Keys it doesn't know are
     * ignored, and new ones it does know are optional, so a report saved before they
     * existed still reads.
     *
     * @param mixed $data
     * @throws ImportFailure
     */
    public static function fromArray(mixed $data): self
    {
        $data = self::map($data);

        $rows = [];
        foreach (self::listOf($data['rows'] ?? null) as $row) {
            $rows[] = self::dataRowFromArray($row);
        }
        $imageRows = [];
        foreach (self::listOf(self::optional($data, 'image_rows', [])) as $row) {
            $imageRows[] = self::imageRowFromArray($row);
        }

        $duration = $data['duration'] ?? null;
        if (!is_int($duration) && !is_float($duration)) {
            throw self::damaged();
        }
        $stop = $data['stop'] ?? null;
        if ($stop !== null && $stop !== self::REFUSED && $stop !== self::STOPPED) {
            throw self::damaged();
        }

        $map = [];
        foreach (self::listOf(self::optional($data, 'listing_map', [])) as $entry) {
            $entry    = self::map($entry);
            $lusterId = $entry['luster_id'] ?? null;
            if ($lusterId !== null && !is_int($lusterId)) {
                throw self::damaged();
            }
            $outcome = self::str($entry, 'outcome');
            if (!in_array($outcome, self::LISTING_OUTCOMES, true)) {
                throw self::damaged();
            }
            $map[] = [
                'id'        => self::int($entry, 'id'),
                'title'     => self::str($entry, 'title'),
                'luster_id' => $lusterId,
                'outcome'   => $outcome,
                'reason'    => self::str($entry, 'reason'),
            ];
        }

        return new self(
            $rows,
            $imageRows,
            (float) $duration,
            self::str($data, 'schema_variant'),
            $stop,
            self::sourceInfoFromArray(self::optional($data, 'source_info', [])),
            $map,
            self::count($data, 'listing_map_cut', 0),
        );
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function dataRowToArray(array $row): array
    {
        $out = [
            'type'          => (string) $row['type'],
            'imported'      => (int) $row['imported'],
            'skipped'       => (int) $row['skipped'],
            'warnings'      => self::stringsOf($row['warnings'] ?? []),
            'errors'        => self::stringsOf($row['errors'] ?? []),
            'skipped_items' => [],
        ];
        foreach ($row['skipped_items'] ?? [] as $item) {
            $out['skipped_items'][] = ['label' => (string) $item['label'], 'reason' => (string) $item['reason']];
        }
        if (self::hasFourCounts($row)) {
            foreach (['created', 'updated', 'unchanged', 'not_imported'] as $key) {
                $out[$key] = (int) $row[$key];
            }
        }
        if (isset($row['missing_images'])) {
            $out['missing_images'] = self::stringsOf($row['missing_images']);
        }
        if (isset($row['cut']) && $row['cut'] !== []) {
            $out['cut'] = array_map('intval', $row['cut']);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function imageRowToArray(array $row): array
    {
        $out = [
            'type'    => (string) $row['type'],
            'copied'  => (int) $row['copied'],
            'skipped' => (int) $row['skipped'],
            'errors'  => self::stringsOf($row['errors'] ?? []),
        ];
        foreach (['already', 'kept'] as $key) {
            if (isset($row[$key])) {
                $out[$key] = (int) $row[$key];
            }
        }
        foreach (['missing_images', 'replaced_images'] as $key) {
            if (isset($row[$key])) {
                $out[$key] = self::stringsOf($row[$key]);
            }
        }
        if (isset($row['missing_advice'])) {
            $out['missing_advice'] = (string) $row['missing_advice'];
        }
        if (isset($row['cut']) && $row['cut'] !== []) {
            $out['cut'] = array_map('intval', $row['cut']);
        }
        return $out;
    }

    /**
     * A list of messages as strings. A step that counted its errors instead of
     * listing them is a bug in that step, never a number to show as text.
     *
     * @return list<string>
     */
    private static function stringsOf(mixed $list): array
    {
        if (!is_array($list)) {
            throw new \LogicException('A result row\'s list of messages has to be a list.');
        }
        return array_values(array_map('strval', $list));
    }

    /** @return array<string,mixed> */
    private static function dataRowFromArray(mixed $row): array
    {
        $row = self::map($row);
        $out = [
            'type'          => self::str($row, 'type'),
            'imported'      => self::count($row, 'imported'),
            'skipped'       => self::count($row, 'skipped'),
            'warnings'      => self::strings($row['warnings'] ?? null),
            'errors'        => self::strings($row['errors'] ?? null),
            'skipped_items' => [],
        ];
        foreach (self::listOf(self::optional($row, 'skipped_items', [])) as $item) {
            $item = self::map($item);
            $out['skipped_items'][] = ['label' => self::str($item, 'label'), 'reason' => self::str($item, 'reason')];
        }
        $four = array_intersect(['created', 'updated', 'unchanged', 'not_imported'], array_keys($row));
        if ($four !== []) {
            // All four or none: a row with some of them was damaged.
            foreach (['created', 'updated', 'unchanged', 'not_imported'] as $key) {
                $out[$key] = self::count($row, $key);
            }
        }
        if (array_key_exists('missing_images', $row)) {
            $out['missing_images'] = self::strings($row['missing_images']);
        }
        return self::withCut($out, $row, self::ROW_LISTS);
    }

    /** @return array<string,mixed> */
    private static function imageRowFromArray(mixed $row): array
    {
        $row = self::map($row);
        $out = [
            'type'    => self::str($row, 'type'),
            'copied'  => self::count($row, 'copied'),
            'skipped' => self::count($row, 'skipped'),
            'errors'  => self::strings($row['errors'] ?? null),
        ];
        foreach (['already', 'kept'] as $key) {
            if (array_key_exists($key, $row)) {
                $out[$key] = self::count($row, $key);
            }
        }
        foreach (['missing_images', 'replaced_images'] as $key) {
            if (array_key_exists($key, $row)) {
                $out[$key] = self::strings($row[$key]);
            }
        }
        if (array_key_exists('missing_advice', $row)) {
            $out['missing_advice'] = self::str($row, 'missing_advice');
        }
        return self::withCut($out, $row, self::IMAGE_ROW_LISTS);
    }

    /**
     * A row's cut counts, when it has any: each one names one of its lists and is a
     * whole number above zero.
     *
     * @param array<string,mixed> $out
     * @param array<string,mixed> $row
     * @param list<string>        $lists
     * @return array<string,mixed>
     */
    private static function withCut(array $out, array $row, array $lists): array
    {
        if (!array_key_exists('cut', $row)) {
            return $out;
        }
        $cut = self::map($row['cut']);
        foreach ($cut as $list => $count) {
            if (!in_array($list, $lists, true) || !is_int($count) || $count < 1) {
                throw self::damaged();
            }
        }
        if ($cut !== []) {
            $out['cut'] = $cut;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function sourceInfoFromArray(mixed $info): array
    {
        $info = self::map($info);
        $out  = [];
        if (array_key_exists('source_key', $info)) {
            $out['source_key'] = self::str($info, 'source_key');
        }
        if (array_key_exists('fanatically_version', $info)) {
            $version = self::map($info['fanatically_version']);
            $state   = self::str($version, 'state');
            if (!in_array($state, self::VERSION_STATES, true)) {
                throw self::damaged();
            }
            $out['fanatically_version'] = ['state' => $state, 'value' => self::str($version, 'value')];
        }
        if (array_key_exists('parts', $info)) {
            $parts = self::map($info['parts']);
            foreach ($parts as $part => $state) {
                if (!is_string($part) || !is_string($state) || !in_array($state, self::PART_STATES, true)) {
                    throw self::damaged();
                }
            }
            $out['parts'] = $parts;
        }
        return $out;
    }

    // Strict readers shared with ImportReport.

    /** @return array<string,mixed> A JSON object: an array with string keys only (an empty one counts). */
    public static function map(mixed $value): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::damaged();
        }
        foreach (array_keys($value) as $key) {
            if (!is_string($key)) {
                throw self::damaged();
            }
        }
        return $value;
    }

    /** @return list<mixed> A JSON list. */
    public static function listOf(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw self::damaged();
        }
        return $value;
    }

    /** @return list<string> */
    public static function strings(mixed $value): array
    {
        $list = self::listOf($value);
        foreach ($list as $item) {
            if (!is_string($item)) {
                throw self::damaged();
            }
        }
        return $list;
    }

    /**
     * An optional field: $default only when the key isn't there at all. One that is
     * there comes back as it is, null included, for the caller's strict reader to
     * judge, so a damaged null is refused rather than read as "none".
     *
     * @param array<string,mixed> $data
     */
    public static function optional(array $data, string $key, mixed $default): mixed
    {
        return array_key_exists($key, $data) ? $data[$key] : $default;
    }

    /** @param array<string,mixed> $data */
    public static function str(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw self::damaged();
        }
        return $value;
    }

    /** @param array<string,mixed> $data */
    public static function int(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (!is_int($value)) {
            throw self::damaged();
        }
        return $value;
    }

    /** A whole number of things, never below zero. Absent: $default, or damaged when there's none. @param array<string,mixed> $data */
    public static function count(array $data, string $key, ?int $default = null): int
    {
        if (!array_key_exists($key, $data) && $default !== null) {
            return $default;
        }
        $value = self::int($data, $key);
        if ($value < 0) {
            throw self::damaged();
        }
        return $value;
    }

    public static function damaged(): ImportFailure
    {
        return new ImportFailure(self::UNREADABLE);
    }
}
