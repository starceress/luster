<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One import's saved report: what was picked and by whom (the header), how it
 ended (the outcome), and the importer's result or the error that stopped it.
 It's kept as JSON in lstr_import_runs.report (format 1) and is what the
 result page, the report download and later checks read. A report never holds
 a connection's details, a server path, a password or a hash.
*/

declare(strict_types=1);

namespace Luster\Import;

final class ImportReport
{
    /** The shape toArray() writes. A reader refuses any other. */
    public const FORMAT = 1;

    /**
     * The most bytes of JSON a saved report may take. Lists are cut to fit (encode()),
     * counts and totals never are.
     */
    public const BUDGET = 2 * 1024 * 1024;

    public const RUNNING  = 'running';
    public const FINISHED = 'finished';
    public const ERRORS   = 'errors';
    public const STOPPED  = 'stopped';
    public const REFUSED  = 'refused';
    public const FAILED   = 'failed';

    /** Every outcome a run can have (lstr_import_runs.outcome). */
    public const OUTCOMES = [self::RUNNING, self::FINISHED, self::ERRORS, self::STOPPED, self::REFUSED, self::FAILED];

    /** How the wizard reached the old data (header connection): never its address or login. */
    public const CONNECTIONS = [
        'live'          => 'a live database connection',
        'same_database' => "Luster's own database",
        'sql_file'      => 'an SQL file you uploaded',
        'files'         => 'BellaBuffs files',
        'template_zip'  => 'a ZIP of your Fanatically folder',
    ];

    /** Where pictures came from (header pictures): never the path or address itself. */
    public const PICTURES = [
        'zip'           => 'a ZIP you uploaded',
        'auto'          => 'the server path, then the web address',
        'server_folder' => 'a folder on this server',
        'none'          => 'none',
    ];

    /** How the Fanatically importer's optional parts read in the text report (ImportResult::$sourceInfo['parts']). */
    private const PART_LABELS = [
        'listing_categories' => 'listing categories',
        'joined_categories'  => 'joined listing categories',
        'wishlist'           => 'Wishlist',
        'kim'                => 'KIM',
        'adoption'           => 'adoption applications',
        'pending_update'     => 'queued member updates',
        'parent_id'          => 'sub-categories',
        'origins'            => 'old Listing Admin and Enthusiast numbers',
        'fff_ids'            => 'FansFansFans IDs',
    ];

    /** Bad UTF-8 (an old site's latin1 title, say) becomes U+FFFD rather than refusing the whole report. */
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** Room left for the cut counts encode() adds, per list it cuts. */
    private const CUT_NOTE_BYTES = 48;

    /**
     * @param array<string,mixed> $header What the wizard knew when the run started (see header())
     * @param string $outcome One of OUTCOMES
     * @param ImportResult|null $result What the importer gave back; null when it didn't
     *        (it threw, it was refused before it ran, or it's still running)
     * @param string $error The run's error line, for a run with no result
     * @param list<array{kind:string,state:string,how:string}> $dispositions Fanatically: what
     *        comes over, as FanaticallyDispositions said when the import ran
     */
    public function __construct(
        public readonly array $header,
        public readonly string $outcome,
        public readonly ?ImportResult $result = null,
        public readonly string $error = '',
        public readonly array $dispositions = [],
    ) {
        if (!in_array($outcome, self::OUTCOMES, true)) {
            throw new \InvalidArgumentException("Unknown import outcome '{$outcome}'.");
        }
    }

    /**
     * The header the wizard fills before a run, from what it already knows. None of
     * it is a secret: the connection and picture places are kinds, never addresses.
     *
     * @param list<string> $steps          What was ticked, in words
     * @param list<string> $picturePlaces  'server_path' and/or 'web_address', when typed
     * @return array<string,mixed>
     */
    public static function header(
        string $source, string $sourceName, int $adminId, string $admin, string $connection,
        array $steps, string $strategy, string $pictures, array $picturePlaces, string $started,
    ): array {
        return [
            'luster_version' => \Luster\Core\Version::CURRENT,
            'source'         => $source,
            'source_name'    => $sourceName,
            'admin_id'       => $adminId,
            'admin'          => $admin,
            'connection'     => $connection,
            'steps'          => array_values($steps),
            'strategy'       => $strategy,
            'pictures'       => $pictures,
            'picture_places' => array_values($picturePlaces),
            'started'        => $started,
            'finished'       => '',
        ];
    }

    /**
     * How a run ended, from what the importer gave back: refused or stopped when it
     * said so, errors when a data row has one (pictures don't count), else finished.
     * No result: refused when nothing could have been written, else failed.
     */
    public static function outcomeOf(?ImportResult $result, bool $refused = false): string
    {
        if ($result === null) {
            return $refused ? self::REFUSED : self::FAILED;
        }
        return match (true) {
            $result->stop === ImportResult::REFUSED => self::REFUSED,
            $result->stop === ImportResult::STOPPED => self::STOPPED,
            $result->dataErrors() > 0               => self::ERRORS,
            default                                 => self::FINISHED,
        };
    }

    /** The same report, with when it finished in its header. */
    public function finishedAt(string $finished): self
    {
        return new self(array_merge($this->header, ['finished' => $finished]), $this->outcome, $this->result, $this->error, $this->dispositions);
    }

    /** The Source ID the import worked under, or '' (ImportResult::$sourceInfo). */
    public function sourceKey(): string
    {
        return (string) ($this->result?->sourceInfo['source_key'] ?? '');
    }

    // -----------------------------------------------------------------------
    // Saving and reading
    // -----------------------------------------------------------------------

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'format'       => self::FORMAT,
            'outcome'      => $this->outcome,
            'header'       => $this->header,
            'result'       => $this->result?->toArray(),
            'error'        => $this->error,
            'dispositions' => $this->dispositions,
        ];
    }

    /**
     * Reads a saved report back: from toArray()'s arrays, or from the JSON encode()
     * made. Anything damaged, or of another format, is refused (ImportFailure with
     * ImportResult::UNREADABLE), never guessed at. Never unserialize().
     *
     * @throws ImportFailure
     */
    public static function fromArray(mixed $data): self
    {
        $data = ImportResult::map($data);
        if (($data['format'] ?? null) !== self::FORMAT) {
            throw ImportResult::damaged();
        }
        $outcome = ImportResult::str($data, 'outcome');
        if (!in_array($outcome, self::OUTCOMES, true)) {
            throw ImportResult::damaged();
        }

        $header = self::headerFromArray($data['header'] ?? null);

        $result = $data['result'] ?? null;
        $result = $result === null ? null : ImportResult::fromArray($result);

        $dispositions = [];
        foreach (ImportResult::listOf(ImportResult::optional($data, 'dispositions', [])) as $entry) {
            $entry = ImportResult::map($entry);
            $state = ImportResult::str($entry, 'state');
            if (!isset(FanaticallyDispositions::STATE_LABELS[$state])) {
                throw ImportResult::damaged();
            }
            $dispositions[] = ['kind' => ImportResult::str($entry, 'kind'), 'state' => $state, 'how' => ImportResult::str($entry, 'how')];
        }

        $error = array_key_exists('error', $data) ? ImportResult::str($data, 'error') : '';

        return new self($header, $outcome, $result, $error, $dispositions);
    }

    /** @throws ImportFailure */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ImportResult::damaged();
        }
        return self::fromArray($data);
    }

    /** @return array<string,mixed> */
    private static function headerFromArray(mixed $header): array
    {
        $header   = ImportResult::map($header);
        $optional = static fn(string $key): string => array_key_exists($key, $header) ? ImportResult::str($header, $key) : '';
        $list     = static fn(string $key): array => array_key_exists($key, $header) ? ImportResult::strings($header[$key]) : [];

        // In header()'s order. source and started are the only ones every report has.
        return [
            'luster_version' => $optional('luster_version'),
            'source'         => ImportResult::str($header, 'source'),
            'source_name'    => $optional('source_name'),
            'admin_id'       => ImportResult::count($header, 'admin_id', 0),
            'admin'          => $optional('admin'),
            'connection'     => $optional('connection'),
            'steps'          => $list('steps'),
            'strategy'       => $optional('strategy'),
            'pictures'       => $optional('pictures'),
            'picture_places' => $list('picture_places'),
            'started'        => ImportResult::str($header, 'started'),
            'finished'       => $optional('finished'),
        ];
    }

    /**
     * The report as JSON, at most $budget bytes. When it's bigger, the longest list
     * (by bytes) is halved again and again until it fits: a row's warnings, errors,
     * skipped items and picture lists, and the listing map. Each cut list keeps how
     * many it left out (a row's cut, the result's listing_map_cut), so a page can say
     * "and N more weren't saved". Counts and totals are never cut.
     *
     * @throws ImportFailure when even with every list emptied it doesn't fit (it can't:
     *         what's left is a few short lines per row)
     */
    public function encode(int $budget = self::BUDGET): string
    {
        $data = $this->toArray();
        $json = json_encode($data, self::JSON);
        if (strlen($json) <= $budget) {
            return $json;
        }
        if ($data['result'] === null) {
            throw new ImportFailure('This report is too big to save.');
        }

        // Each pass works out the cuts from byte counts, then encodes once to check.
        // The cut counts it adds take a little room, so a pass can come up a few bytes
        // short; the next one takes a little more.
        for ($pass = 0; $pass < 20; $pass++) {
            $data['result'] = self::cutToFit($data['result'], strlen($json) - $budget);
            $json = json_encode($data, self::JSON);
            if (strlen($json) <= $budget) {
                return $json;
            }
        }
        throw new ImportFailure('This report is too big to save.');
    }

    /**
     * Cuts lists in $result (ImportResult::toArray()'s shape) until about $over bytes
     * are gone, longest list first, each by half.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private static function cutToFit(array $result, int $over): array
    {
        // Every list that can be cut, as [where, which list], with its items' sizes.
        $lists = [];
        foreach ($result['rows'] as $i => $row) {
            foreach (ImportResult::ROW_LISTS as $name) {
                if (!empty($row[$name])) {
                    $lists[] = ['rows', $i, $name];
                }
            }
        }
        foreach ($result['image_rows'] as $i => $row) {
            foreach (ImportResult::IMAGE_ROW_LISTS as $name) {
                if (!empty($row[$name])) {
                    $lists[] = ['image_rows', $i, $name];
                }
            }
        }
        if ($result['listing_map'] !== []) {
            $lists[] = ['listing_map', null, null];
        }

        $sizes = [];
        $kept  = [];
        foreach ($lists as $k => $at) {
            $items = self::listAt($result, $at);
            $sizes[$k] = array_map(static fn(mixed $item): int => strlen(json_encode($item, self::JSON)), $items);
            $kept[$k]  = count($items);
        }
        $bytes = static function (int $k) use (&$sizes, &$kept): int {
            $n = $kept[$k];
            return $n === 0 ? 0 : array_sum(array_slice($sizes[$k], 0, $n)) + $n - 1;
        };

        $cutLists = [];
        while ($over > 0) {
            $longest = null;
            foreach (array_keys($lists) as $k) {
                if ($kept[$k] > 0 && ($longest === null || $bytes($k) > $bytes($longest))) {
                    $longest = $k;
                }
            }
            if ($longest === null) {
                break; // nothing left to cut; encode() gives up
            }
            $before         = $bytes($longest);
            $kept[$longest] = intdiv($kept[$longest], 2);
            $over          -= $before - $bytes($longest);
            if (!isset($cutLists[$longest])) {
                $cutLists[$longest] = true;
                $over += self::CUT_NOTE_BYTES;
            }
        }

        foreach (array_keys($cutLists) as $k) {
            [$where, $i, $name] = $lists[$k];
            $items = self::listAt($result, $lists[$k]);
            $left  = count($items) - $kept[$k];
            if ($left <= 0) {
                continue;
            }
            if ($where === 'listing_map') {
                $result['listing_map']      = array_slice($items, 0, $kept[$k]);
                $result['listing_map_cut'] += $left;
            } else {
                $result[$where][$i][$name]        = array_slice($items, 0, $kept[$k]);
                $result[$where][$i]['cut'][$name] = (int) ($result[$where][$i]['cut'][$name] ?? 0) + $left;
            }
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $result
     * @param array{0:string,1:int|null,2:string|null} $at
     * @return list<mixed>
     */
    private static function listAt(array $result, array $at): array
    {
        [$where, $i, $name] = $at;
        return $where === 'listing_map' ? $result['listing_map'] : $result[$where][$i][$name];
    }

    // -----------------------------------------------------------------------
    // The text download
    // -----------------------------------------------------------------------

    /**
     * The report as plain text: the header, the outcome, then the importer's own
     * lines (ImportResult::textLines()) and what comes over.
     *
     * @param string $state For a run whose row still says running, what its lock says
     *                      (ImportRuns::stateOf()): 'busy', 'unfinished' or 'unknown'
     */
    public function toText(string $state = ''): string
    {
        $h     = $this->header;
        $lines = ['Luster Import Report'];
        if ($h['luster_version'] !== '') {
            $lines[] = 'Luster version: ' . $h['luster_version'];
        }
        $lines[] = 'Started: ' . $h['started'] . ($h['finished'] !== '' ? '   Finished: ' . $h['finished'] : '');
        if ($h['admin'] !== '') {
            $lines[] = 'Run by: ' . $h['admin'];
        }
        $source  = $h['source_name'] !== '' ? $h['source_name'] : $h['source'];
        $key     = $this->sourceKey();
        $lines[] = 'Source: ' . $source . ($key !== '' ? ' (Source ID ' . $key . ')' : '');
        if (isset(self::CONNECTIONS[$h['connection']])) {
            $lines[] = 'Read from: ' . self::CONNECTIONS[$h['connection']];
        }
        $lines = array_merge($lines, $this->sourceInfoLines());
        if ($h['steps'] !== []) {
            $lines[] = 'Picked: ' . implode(', ', $h['steps']);
        }
        if ($h['strategy'] !== '') {
            $lines[] = 'Already in Luster: ' . ($h['strategy'] === 'overwrite' ? 'Overwrite' : 'Skip');
        }
        if (isset(self::PICTURES[$h['pictures']])) {
            $lines[] = 'Pictures from: ' . self::PICTURES[$h['pictures']];
        }
        $lines[] = 'Outcome: ' . $this->outcomeWords($state);
        if ($this->error !== '') {
            $lines[] = 'Error: ' . $this->error;
        }

        if ($this->result !== null) {
            $lines[] = str_repeat('=', 60);
            $lines   = array_merge($lines, $this->result->textLines(false));
        }

        if ($this->dispositions !== []) {
            $lines[] = str_repeat('=', 60);
            $lines[] = 'What comes over from Fanatically';
            foreach (FanaticallyDispositions::STATE_LABELS as $stateKey => $label) {
                $kinds = array_filter($this->dispositions, static fn(array $d): bool => $d['state'] === $stateKey);
                if ($kinds === []) {
                    continue;
                }
                $lines[] = $label . ':';
                foreach ($kinds as $d) {
                    $lines[] = '  ' . $d['kind'] . ': ' . $d['how'];
                }
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** The outcome in words, for the text report. */
    public function outcomeWords(string $state = ''): string
    {
        return match ($this->outcome) {
            self::FINISHED => 'finished',
            self::ERRORS   => 'finished, with ' . $this->result?->dataErrors() . ' problem(s) listed below',
            self::STOPPED  => 'stopped partway. What it saved before it stopped is still in Luster.',
            self::REFUSED  => 'nothing was imported',
            self::FAILED   => 'failed. Some things may already be saved; check the lines below.',
            default        => match ($state) {
                'busy'       => 'still running',
                'unfinished' => "didn't finish (the server may have stopped it). Some things may already be saved.",
                default      => "Luster hasn't recorded this import finishing. It may still be running.",
            },
        };
    }

    /**
     * What the importer found out about its source: Fanatically's version stamp and
     * the optional parts it looked for. The text report and the run's page both
     * print these.
     *
     * @return list<string>
     */
    public function sourceInfoLines(): array
    {
        $info  = $this->result?->sourceInfo ?? [];
        $lines = [];
        if (isset($info['fanatically_version'])) {
            $version = $info['fanatically_version'];
            $lines[] = match ($version['state']) {
                'stamped' => 'Fanatically says its database was last upgraded by version ' . $version['value'],
                'none'    => "Fanatically's database has no version stamp (older than 1.1.16, or never upgraded)",
                default   => "Luster couldn't read Fanatically's version stamp",
            };
        }
        if (isset($info['parts']) && $info['parts'] !== []) {
            $byState = ['present' => [], 'absent' => [], 'unreadable' => []];
            foreach ($info['parts'] as $part => $state) {
                $byState[$state][] = self::PART_LABELS[$part] ?? $part;
            }
            $words = ['present' => 'found', 'absent' => 'not found', 'unreadable' => "couldn't check"];
            $parts = [];
            foreach ($byState as $state => $names) {
                if ($names !== []) {
                    $parts[] = $words[$state] . ': ' . implode(', ', $names);
                }
            }
            $lines[] = 'Optional parts: ' . implode('; ', $parts);
        }
        return $lines;
    }
}
