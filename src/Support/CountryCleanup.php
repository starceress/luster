<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Clean Up Countries: turns the country spellings an owner chooses ("UK", "U.K.") into
 one country from Luster's list, for the listings they choose.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Core\Config;
use Luster\Core\Countries;
use Luster\Core\Database;
use Luster\Models\Listing;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\MemberRepo;
use Luster\Repositories\PendingUpdateRepo;

/**
 * docs/PLAN_country-cleanup-2026-12-16.md, with Star's decisions:
 *
 * - S1: no undo. The page asks for a backup and offers the list of what will change.
 * - S2: waiting update requests with a chosen spelling are changed in the same run, so
 *   approving one later can't bring the old spelling back.
 * - S3: every member of the chosen listings, whatever their status.
 * - S4: apply() changes nothing if anything changed since the preview.
 *
 * Spellings are compared byte for byte everywhere: "UK", "uk" and "UK " are three.
 *
 * preview() writes the change list, one CSV of every member and request that would change
 * (CountryCleanupFiles), and gives back the record of it that the session keeps. That file
 * is what the owner downloads and the only thing apply() works from: it makes the list
 * again, stops if the two differ, and then changes exactly the rows in the file, each only
 * while it still has its old value. So nobody outside the download is ever changed. A run
 * cut short is finished by running it again.
 *
 * Each member table is counted and changed once, also when listings share it. A table
 * shared with a listing that wasn't chosen is left alone and named.
 *
 * @phpstan-type Table array{table: string, dbprefix: string, listings: array<int, string>, skipped: string, unreadable: bool}
 * @phpstan-type Preview array{
 *     handle: string, hash: string, time: int, listings: list<int>, sources: list<string>, target: string,
 *     members: int, requests: int,
 *     tables: list<array{name: string, members: int, requests: int, skipped: string}>,
 *     unreadable_requests: int, long_requests: int
 * }
 */
final class CountryCleanup
{
    public const TOO_OLD = 'This preview is over an hour old. Choose the spellings and preview them again.';

    /** What `lstr_pending_updates.changes` (TEXT) holds. A non-strict server cuts anything longer. */
    private const MAX_CHANGES = 65535;

    /** Members changed per transaction. */
    private const BATCH = 500;

    private const MEMBER   = 'Member';
    private const REQUEST  = 'Update request';
    private const HEADINGS = ['Type', 'Listing', 'Table', 'Name', 'Email', 'Status', 'Country now', 'Country after', 'Request', 'Request check'];

    private readonly MemberRepo $members;
    private readonly PendingUpdateRepo $requests;

    /** @param (\Closure(string): void)|null $onStep Tests only: told each step of apply() as it's reached. */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly CountryCleanupFiles $files,
        private readonly ?\Closure $onStep = null,
    ) {
        $this->members  = new MemberRepo($db, $config);
        $this->requests = new PendingUpdateRepo($db);
    }

    public static function for(Application $app, CountryCleanupFiles $files): self
    {
        return new self($app->getDatabase(), $app->getConfig(), $files);
    }

    // -----------------------------------------------------------------------
    // Choosing
    // -----------------------------------------------------------------------

    /**
     * The listings with a member table, A to Z. One whose table can't be checked is left in:
     * spellings() names it.
     *
     * @return list<Listing>
     */
    public function listings(): array
    {
        return array_values(array_filter((new ListingRepo($this->db, $this->config))->getAll(), function (Listing $l): bool {
            try {
                return $this->members->hasTable($l->dbprefix);
            } catch (\Throwable) {
                return true;
            }
        }));
    }

    /**
     * Every country saved in these listings, A to Z, each byte for byte, with its members of
     * each status, the waiting update requests that ask for it, how many of the listings
     * have it, and whether it's on Luster's list. `problems` names what couldn't be read.
     *
     * @param list<int> $listingIds
     * @return array{spellings: list<array{country: string, approved: int, pending: int, rejected: int, requests: int, listings: int, on_list: bool}>, problems: list<string>}
     */
    public function spellings(array $listingIds): array
    {
        $found    = [];
        $problems = [];
        $add      = static function (string $country, array $counts, array $ids) use (&$found): void {
            $key = 'c' . $country; // never a bare number, which PHP would make an int key
            $row = $found[$key] ?? ['country' => $country, 'approved' => 0, 'pending' => 0, 'rejected' => 0, 'requests' => 0, 'ids' => []];
            foreach ($counts as $what => $n) {
                $row[$what] += $n;
            }
            $row['ids'] += array_fill_keys($ids, true);
            $found[$key] = $row;
        };

        foreach ($this->tables($listingIds) as $table) {
            try {
                foreach ($this->members->countrySpellings($table['dbprefix']) as $row) {
                    $add($row['country'], ['approved' => $row['approved'], 'pending' => $row['pending'], 'rejected' => $row['rejected']], array_keys($table['listings']));
                }
            } catch (\Throwable $e) {
                self::note($table['table'] . ' could not be read', $e);
                $problems[] = "Couldn't read the members of " . self::names($table['listings']) . '.';
            }
        }
        try {
            foreach ($this->requests->eachStored($listingIds) as $request) {
                foreach (self::countriesIn($request['changes']) ?? [] as $country) {
                    $add($country, ['requests' => 1], [$request['listing_id']]);
                }
            }
        } catch (\Throwable $e) {
            self::note('update requests could not be read', $e);
            $problems[] = "Couldn't read the waiting update requests.";
        }

        $list = Countries::list();
        $rows = array_map(static function (array $row) use ($list): array {
            $listings = count($row['ids']);
            unset($row['ids']);

            return $row + ['listings' => $listings, 'on_list' => in_array($row['country'], $list, true)];
        }, array_values($found));
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['country'], $b['country']) ?: strcmp($a['country'], $b['country']));

        return ['spellings' => $rows, 'problems' => $problems];
    }

    // -----------------------------------------------------------------------
    // Preview
    // -----------------------------------------------------------------------

    /**
     * Checks the choices and writes the change list. Saves nothing to the database.
     *
     * $allowed: spellings an earlier preview in this session accepted for the same listings
     * and country. They're accepted again although none may be left, so a run cut short with
     * "UK" finished and "U.K." not can be sent again with both.
     *
     * @param list<int>    $listingIds
     * @param list<string> $sources
     * @param list<string> $allowed
     * @return Preview
     * @throws CountryCleanupRefused
     */
    public function preview(array $listingIds, array $sources, string $target, array $allowed = []): array
    {
        [$listingIds, $sources, $tables] = $this->choices($listingIds, $sources, $target, $allowed);

        try {
            [$handle, $lock] = $this->files->create();
        } catch (\Throwable $e) {
            throw self::cantWrite($e);
        }
        try {
            $list = $this->writeList($this->files->list($handle), $tables, $sources, $target);
            self::refuseNothing($list, $target);
        } catch (\Throwable $e) {
            $this->files->remove($handle, $lock);
            throw $e instanceof CountryCleanupRefused ? $e : self::cantWrite($e);
        }
        CountryCleanupFiles::release($lock);

        return ['handle' => $handle, 'time' => $this->files->now(), 'listings' => $listingIds, 'sources' => $sources, 'target' => $target] + $list;
    }

    /**
     * Takes a preview's list for use: not over an hour old, still there, and exactly as it
     * was written. The lock comes first, so nothing can remove or replace the file after
     * it's been checked.
     *
     * @param Preview $preview
     * @return resource its lock
     * @throws CountryCleanupRefused
     */
    public function hold(array $preview, bool $exclusive): mixed
    {
        $lock = $this->files->hold($preview['handle'], $exclusive);
        if ($lock === CountryCleanupFiles::BUSY) {
            throw new CountryCleanupRefused('This list is being used in another tab. Try again in a moment.');
        }
        if (!is_resource($lock)) {
            throw new CountryCleanupRefused('This preview is out of date. Choose the spellings and preview them again.', true);
        }
        if ($preview['time'] < $this->files->now() - CountryCleanupFiles::LIFETIME) {
            CountryCleanupFiles::release($lock);
            throw new CountryCleanupRefused(self::TOO_OLD, true);
        }
        $hash = hash_file('sha256', $this->files->list($preview['handle']));
        if ($hash === false || !hash_equals($preview['hash'], $hash)) {
            CountryCleanupFiles::release($lock);
            throw new CountryCleanupRefused("This preview's list isn't the one Luster saved, so it can't be used. Choose the spellings and preview them again.", true);
        }

        return $lock;
    }

    // -----------------------------------------------------------------------
    // Apply
    // -----------------------------------------------------------------------

    /**
     * Changes what the preview listed, or nothing at all when that's no longer exactly what
     * would change: then `changed` is true and `preview` is the new one, to be looked at and
     * applied again. The caller has already checked for a backup (S1).
     *
     * @param Preview $preview
     * @return array{changed: bool, preview: Preview, tables: list<array{name: string, listed: int, done: int, failed: bool, unsure: bool}>, requests: array{listed: int, done: int, failed: int}, stopped: bool}
     * @throws CountryCleanupRefused
     */
    public function apply(array $preview): array
    {
        $handle   = $preview['handle'];
        $lock     = $this->hold($preview, true);
        $finished = false; // true once this list is of no more use, so its files go
        try {
            [$listingIds, $sources, $tables] = $this->choices($preview['listings'], $preview['sources'], $preview['target'], $preview['sources']);
            try {
                $again = $this->writeList($this->files->check($handle), $tables, $sources, $preview['target']);
            } catch (\Throwable $e) {
                throw self::cantWrite($e);
            }

            if (!hash_equals($preview['hash'], $again['hash'])) {
                $finished = true;
                self::refuseNothing($again, $preview['target'], true);
                if (!rename($this->files->check($handle), $this->files->list($handle))) {
                    throw new CountryCleanupRefused('Some members changed since your preview, so nothing was changed. Choose the spellings and preview them again.', true);
                }
                $finished = false;

                return [
                    'changed'  => true,
                    'preview'  => ['handle' => $handle, 'time' => $this->files->now(), 'listings' => $listingIds, 'sources' => $sources, 'target' => $preview['target']] + $again,
                    'tables'   => [],
                    'requests' => ['listed' => 0, 'done' => 0, 'failed' => 0],
                    'stopped'  => false,
                ];
            }

            $this->step('checked');
            $finished = true;

            return ['changed' => false, 'preview' => $preview] + $this->changeListed($this->files->list($handle), $tables, $sources, $preview['target']);
        } finally {
            if ($finished) {
                $this->files->remove($handle, $lock);
            } else {
                CountryCleanupFiles::release($lock);
            }
        }
    }

    /**
     * Goes through the list and changes each row it names, and nothing else. Members go in
     * transactions of BATCH; one that fails is rolled back and ends that table, and the rest
     * carry on. A MyISAM table keeps what it had changed, and `done` counts that too. When
     * that can't be counted, `unsure` is true and `done` is the least it can be. Running it
     * again finishes it either way.
     *
     * A rollback that fails leaves the connection in a transaction nobody can end, where
     * nothing more would really be saved. Then everything after it is left alone and counted
     * as failed, and `stopped` is true, so the caller writes nothing more either.
     *
     * @param array<string, Table> $tables
     * @param list<string> $sources
     * @return array{tables: list<array{name: string, listed: int, done: int, failed: bool, unsure: bool}>, requests: array{listed: int, done: int, failed: int}, stopped: bool}
     */
    private function changeListed(string $path, array $tables, array $sources, string $target): array
    {
        $byName = [];
        foreach ($tables as $table) {
            $byName['t' . $table['table']] = $table;
        }
        $results  = [];
        $requests = ['listed' => 0, 'done' => 0, 'failed' => 0];
        $open     = null; // the table whose transaction is open
        $rows     = 0;    // rows gone through in it
        $changed  = [];   // and the address of each member changed
        $stopped  = false;

        $finish = function () use (&$open, &$rows, &$changed, &$results, &$stopped, $byName, $target): void {
            if ($open === null) {
                return;
            }
            $key = $open;
            try {
                $this->db->commit();
                $results[$key]['done'] += count($changed);
            } catch (\Throwable $e) {
                $stopped = !$this->failed($results[$key], $e, $byName[$key]['dbprefix'], $changed, $target);
            }
            [$open, $rows, $changed] = [null, 0, []];
        };

        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new CountryCleanupRefused('This preview is out of date. Choose the spellings and preview them again.', true);
        }
        try {
            fgetcsv($file, null, ',', '"', ''); // the headings
            while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
                if (count($row) !== count(self::HEADINGS)) {
                    continue;
                }
                $row = array_map(static fn (mixed $v): string => self::unguard((string) $v), $row);

                if ($row[0] === self::REQUEST) {
                    $finish();
                    if ($requests['listed']++ === 0) {
                        $this->step('requests');
                    }
                    if ($stopped) {
                        $requests['failed']++;
                        continue;
                    }
                    try {
                        $requests['done'] += $this->changeRequest((int) $row[8], $row[9], $sources, $target);
                    } catch (\Throwable $e) {
                        self::note('update request ' . (int) $row[8] . ' could not be changed', $e);
                        $requests['failed']++;
                    }
                    continue;
                }

                $key = 't' . $row[2];
                if (!isset($byName[$key])) {
                    continue;
                }
                if (!isset($results[$key])) {
                    $finish();
                    $this->step($row[2]);
                    $results[$key] = ['name' => self::names($byName[$key]['listings']), 'listed' => 0, 'done' => 0, 'failed' => false, 'unsure' => false];
                }
                $results[$key]['listed']++;
                if ($stopped) {
                    $results[$key]['failed'] = true;
                }
                if ($results[$key]['failed']) {
                    continue;
                }
                try {
                    if ($open === null) {
                        $this->db->beginTransaction();
                        $open = $key;
                    }
                    if ($this->members->replaceCountry($byName[$key]['dbprefix'], $row[4], $row[6], $target) > 0) {
                        $changed[] = $row[4];
                    }
                } catch (\Throwable $e) {
                    $stopped = !$this->failed($results[$key], $e, $byName[$key]['dbprefix'], $changed, $target);
                    [$open, $rows, $changed] = [null, 0, []];
                    continue;
                }
                if (++$rows >= self::BATCH) {
                    $finish();
                }
            }
            $finish();
        } finally {
            fclose($file);
        }

        if ($stopped) {
            error_log('[Luster] Clean Up Countries: stopped, because a rollback failed. Nothing after it was changed.');
        }

        return ['tables' => array_values($results), 'requests' => $requests, 'stopped' => $stopped];
    }

    /**
     * Ends a table: rolls its open batch back, then counts whichever of that batch's members
     * still have the new country, because a table without transactions keeps them. False when
     * the rollback failed, so nothing more can be written.
     *
     * @param array{name: string, listed: int, done: int, failed: bool, unsure: bool} $result
     * @param list<string> $changed the batch's changed members
     */
    private function failed(array &$result, \Throwable $e, string $dbprefix, array $changed, string $target): bool
    {
        self::note('stopped in ' . $result['name'], $e);
        $result['failed'] = true;
        try {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
        } catch (\Throwable $again) {
            // Nothing read on this connection now says what will be there afterwards.
            self::note('could not roll back', $again);
            $result['unsure'] = $changed !== [];

            return false;
        }
        try {
            $result['done'] += $this->members->countWithCountry($dbprefix, $changed, $target);
        } catch (\Throwable $again) {
            self::note('could not count what stayed changed in ' . $result['name'], $again);
            $result['unsure'] = true;
        }

        return true;
    }

    /**
     * Changes one waiting request, if it's still the one the list was made from.
     *
     * @param list<string> $sources
     */
    private function changeRequest(int $id, string $check, array $sources, string $target): int
    {
        $stored = $this->requests->storedChanges($id);
        if ($stored === null || !hash_equals($check, hash('sha256', $stored))) {
            return 0;
        }
        $new = self::withCountry($stored, $sources, $target);

        return $new === null || strlen($new) > self::MAX_CHANGES ? 0 : $this->requests->replaceStoredChanges($id, $stored, $new);
    }

    // -----------------------------------------------------------------------
    // The change list
    // -----------------------------------------------------------------------

    /**
     * Writes every member and waiting request that would change to $path, and counts them
     * from that same pass. The rows come in a fixed order, so the same database always gives
     * the same file. On MySQL they're read on a connection of their own, unbuffered.
     *
     * @param array<string, Table> $tables
     * @param list<string> $sources
     * @return array{hash: string, members: int, requests: int, tables: list<array{name: string, members: int, requests: int, skipped: string}>, unreadable_requests: int, long_requests: int}
     */
    private function writeList(string $path, array $tables, array $sources, string $target): array
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new \RuntimeException('the list could not be started in storage/cache');
        }
        $hash  = hash_init('sha256');
        $write = static function (string $text) use ($file, $hash): void {
            if (fwrite($file, $text) !== strlen($text)) {
                throw new \RuntimeException('the list could not be written to storage/cache (the disk may be full)');
            }
            hash_update($hash, $text);
        };
        $put = static function (array $fields) use ($write): void {
            $write(implode(',', array_map(static fn (string $f): string => '"' . str_replace('"', '""', self::guard($f)) . '"', $fields)) . "\r\n");
        };

        $counts = [];
        $keyOf  = []; // listing id => its table's key
        $result = ['members' => 0, 'requests' => 0, 'unreadable_requests' => 0, 'long_requests' => 0];
        try {
            $write("\u{FEFF}"); // so a spreadsheet reads the file as UTF-8
            $put(self::HEADINGS);

            $reader  = $this->reader();
            $members = new MemberRepo($reader, $this->config);
            foreach ($tables as $key => $table) {
                $name         = self::names($table['listings']);
                $counts[$key] = ['name' => $name, 'members' => 0, 'requests' => 0, 'skipped' => $table['skipped']];
                $keyOf       += array_fill_keys(array_keys($table['listings']), $key);
                if ($table['unreadable'] || !$this->members->hasCountryColumn($table['dbprefix'])) {
                    continue;
                }
                foreach ($members->eachWithCountry($table['dbprefix'], $sources) as $member) {
                    $counts[$key]['members']++;
                    if ($table['skipped'] === '') {
                        $result['members']++;
                        $put([self::MEMBER, $name, $table['table'], $member['name'], $member['email'], ucfirst($member['status']), $member['country'], $target, '', '']);
                    }
                }
            }

            foreach ((new PendingUpdateRepo($reader))->eachStored(array_keys($keyOf)) as $request) {
                $key = $keyOf[$request['listing_id']];
                $now = self::countriesIn($request['changes']);
                if ($now === null) {
                    $result['unreadable_requests']++;
                    continue;
                }
                $new = self::withCountry($request['changes'], $sources, $target);
                if ($new === null) {
                    continue;
                }
                if (strlen($new) > self::MAX_CHANGES) {
                    $result['long_requests']++;
                    continue;
                }
                $counts[$key]['requests']++;
                if ($tables[$key]['skipped'] === '') {
                    $result['requests']++;
                    $put([self::REQUEST, $tables[$key]['listings'][$request['listing_id']], '', '', $request['email'], 'Waiting', implode(' / ', $now), $target, (string) $request['id'], hash('sha256', $request['changes'])]);
                }
            }
            if (!fflush($file)) {
                throw new \RuntimeException('the list could not be written to storage/cache (the disk may be full)');
            }
        } finally {
            fclose($file);
        }

        $shown = [];
        foreach ($counts as $key => $count) {
            if ($count['members'] + $count['requests'] > 0 || $tables[$key]['unreadable']) {
                $shown[] = $count;
            }
        }

        return $result + ['hash' => hash_final($hash), 'tables' => $shown];
    }

    /**
     * A spreadsheet runs a cell that starts with one of these as a formula, and fans type
     * their own names. Such a value gets an apostrophe in front, which unguard() takes off
     * again (so one that already starts with an apostrophe gets one too).
     */
    private static function guard(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r'", $value[0]) ? "'" . $value : $value;
    }

    private static function unguard(string $value): string
    {
        return str_starts_with($value, "'") ? substr($value, 1) : $value;
    }

    /**
     * Where the list is read: on MySQL a connection of its own that gives one row at a time,
     * so a listing with thousands of members is never in memory at once.
     */
    private function reader(): Database
    {
        if ($this->db->isSqlite()) {
            return $this->db;
        }
        $reader = $this->db->another();
        $reader->pdo()->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

        return $reader;
    }

    // -----------------------------------------------------------------------
    // Checking the choices
    // -----------------------------------------------------------------------

    /**
     * Checks everything the form sent against the database, whatever it was.
     *
     * @param list<int>    $listingIds
     * @param list<string> $sources
     * @param list<string> $allowed
     * @return array{0: list<int>, 1: non-empty-list<string>, 2: array<string, Table>}
     * @throws CountryCleanupRefused
     */
    private function choices(array $listingIds, array $sources, string $target, array $allowed): array
    {
        $listingIds = array_values(array_unique($listingIds));
        sort($listingIds);
        if ($listingIds === []) {
            throw new CountryCleanupRefused('Choose at least one listing.');
        }
        $sources = array_values(array_unique($sources, SORT_STRING));
        if ($sources === []) {
            throw new CountryCleanupRefused('Choose at least one spelling to change.');
        }
        if (!in_array($target, Countries::list(), true)) {
            throw new CountryCleanupRefused('Choose the country to change them to.');
        }
        $sources = array_values(array_filter($sources, static fn (string $s): bool => $s !== $target));
        if ($sources === []) {
            throw new CountryCleanupRefused("Nothing to change: those members already have \"{$target}\".");
        }
        sort($sources, SORT_STRING);

        $tables = $this->tables($listingIds);
        $known  = [];
        foreach ($tables as $table) {
            $known += $table['listings'];
        }
        if (array_diff($listingIds, array_keys($known)) !== []) {
            throw new CountryCleanupRefused('One of those listings was deleted or has no members set up. Choose the listings again.', true);
        }

        $stored = $allowed;
        foreach ($tables as $key => $table) {
            try {
                $stored = array_merge($stored, array_column($this->members->countrySpellings($table['dbprefix']), 'country'));
                if ($table['skipped'] === '' && MemberRepo::tooLong($this->members->columnWidths($table['dbprefix']), ['country' => $target]) !== []) {
                    $tables[$key]['skipped'] = "Its country column is too short for \"{$target}\".";
                }
            } catch (\Throwable $e) {
                self::note($table['table'] . ' could not be read', $e);
                $tables[$key]['skipped']    = "Luster couldn't read its members.";
                $tables[$key]['unreadable'] = true;
            }
        }
        try {
            foreach ($this->requests->eachStored($listingIds) as $request) {
                $stored = array_merge($stored, self::countriesIn($request['changes']) ?? []);
            }
        } catch (\Throwable $e) {
            self::note('update requests could not be read', $e);
            throw new CountryCleanupRefused("Luster couldn't read the waiting update requests, so nothing was changed. The error log says why.");
        }
        foreach ($sources as $source) {
            if (!in_array($source, $stored, true)) {
                throw new CountryCleanupRefused("\"{$source}\" isn't saved in the listings you chose. Choose the spellings again.");
            }
        }

        return [$listingIds, $sources, $tables];
    }

    /**
     * The member tables these listings use, each once, in the listings' A to Z order. Two
     * names that differ only in capitals are one table when the server says so (its
     * lower_case_table_names).
     *
     * @param list<int> $listingIds
     * @return array<string, Table>
     */
    private function tables(array $listingIds): array
    {
        $fold   = $this->db->isSqlite() || (int) $this->db->pdo()->query('SELECT @@lower_case_table_names')->fetchColumn() !== 0;
        $chosen = array_fill_keys($listingIds, true);
        $tables = [];
        $others = [];
        foreach ((new ListingRepo($this->db, $this->config))->getAll() as $listing) {
            $table = $this->members->tableNameFor($listing->dbprefix);
            if ($table === '') {
                continue;
            }
            $key  = 't' . ($fold ? strtolower($table) : $table);
            $name = $listing->subject !== '' ? $listing->subject : $listing->title;
            if (!isset($chosen[(int) $listing->id])) {
                $others[$key][] = $name;
                continue;
            }
            try {
                if (!$this->members->hasTable($listing->dbprefix)) {
                    continue;
                }
            } catch (\Throwable) {
                // Kept: whoever reads it finds out why, and names it.
            }
            $tables[$key] ??= ['table' => $table, 'dbprefix' => $listing->dbprefix, 'listings' => [], 'skipped' => '', 'unreadable' => false];
            $tables[$key]['listings'][(int) $listing->id] = $name;
        }
        foreach ($tables as $key => $table) {
            if (isset($others[$key])) {
                $tables[$key]['skipped'] = 'Its members are shared with ' . self::names($others[$key]) . ", which you didn't choose. Choose "
                    . (count($others[$key]) + count($table['listings']) > 2 ? 'all of them' : 'both') . ' to change them.';
            }
        }

        return $tables;
    }

    // -----------------------------------------------------------------------
    // A request's country
    // -----------------------------------------------------------------------

    /**
     * The countries in a stored request, as approving it would save them: without the
     * spaces round them (PendingUpdateRepo). [] when it has none, null when it can't be read.
     *
     * @return list<string>|null
     */
    private static function countriesIn(string $changes): ?array
    {
        $decoded = json_decode($changes, true);
        if (!is_array($decoded)) {
            return null;
        }
        $found = [];
        foreach ($decoded as $key => $value) {
            if (strtolower((string) $key) === 'country' && is_string($value) && trim($value) !== '') {
                $found[] = trim($value);
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The request with each chosen spelling changed and everything else kept, or null when
     * it has none of them.
     *
     * @param list<string> $sources
     */
    private static function withCountry(string $changes, array $sources, string $target): ?string
    {
        $decoded = json_decode($changes, false, 512, JSON_BIGINT_AS_STRING);
        if (!$decoded instanceof \stdClass) {
            return null;
        }
        $changed = false;
        foreach (get_object_vars($decoded) as $key => $value) {
            if (strtolower((string) $key) === 'country' && is_string($value)
                && (in_array($value, $sources, true) || in_array(trim($value), $sources, true))) {
                $decoded->{$key} = $target;
                $changed         = true;
            }
        }

        return $changed
            ? json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)
            : null;
    }

    // -----------------------------------------------------------------------
    // Small things
    // -----------------------------------------------------------------------

    /** @param array<int, string> $names */
    private static function names(array $names): string
    {
        $names = array_values($names);
        $last  = (string) array_pop($names);

        return $names === [] ? $last : implode(', ', $names) . ' and ' . $last;
    }

    /** @param array{members: int, requests: int, tables: list<array{name: string, members: int, requests: int, skipped: string}>} $list */
    private static function refuseNothing(array $list, string $target, bool $previewIsGone = false): void
    {
        if ($list['members'] + $list['requests'] > 0) {
            return;
        }
        $why = array_map(static fn (array $t): string => $t['name'] . ': ' . $t['skipped'], $list['tables']);
        throw new CountryCleanupRefused($why === []
            ? 'Nothing to change: nobody in the listings you chose has those spellings any more.'
            : "Nothing was changed to \"{$target}\". " . implode(' ', $why), $previewIsGone);
    }

    private static function cantWrite(\Throwable $e): CountryCleanupRefused
    {
        self::note('the list could not be made', $e);

        return new CountryCleanupRefused("Luster couldn't make the list of what would change, so nothing was changed. The error log says why.");
    }

    private static function note(string $what, \Throwable $e): void
    {
        error_log('[Luster] Clean Up Countries: ' . $what . ': ' . $e::class . ': ' . $e->getMessage());
    }

    private function step(string $step): void
    {
        if ($this->onStep !== null) {
            ($this->onStep)($step);
        }
    }
}
