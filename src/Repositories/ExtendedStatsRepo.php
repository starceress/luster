<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The numbers behind the Statistics page: memberships by join month, by
 country, and per listing, read strictly so a listing that can't be read is
 never counted as having nobody.
*/

declare(strict_types=1);

namespace Luster\Repositories;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\SiteClock;
use Luster\Models\Listing;

/**
 * The selected listings (Extended Stats plan, 2.1): every registry listing, as the
 * Dashboard's member total counts them (S5 = A), or the one picked (S4). Every number
 * comes from that one set.
 *
 * Member tables are read by this class alone, listing by listing:
 *  - a blank or invalid prefix, or a table that isn't there, is NO_STORAGE;
 *  - a table whose existence can't be checked, or that fails to read, is UNREADABLE
 *    with the reason (the database's error code, nothing more);
 *  - the reads go in UNION ALL chunks of CHUNK tables; a chunk that fails is read again
 *    table by table, so one bad table doesn't take the others with it;
 *  - a table several listings name is read once and counted for each of them (as the
 *    Dashboard counts it), and those listings say so (shared_with).
 *
 * Memberships, not people: a fan in two listings counts twice. Only approved
 * memberships count in growth and countries.
 */
final class ExtendedStatsRepo
{
    public const CHUNK = 100;

    public const COUNTED    = 'counted';
    public const NO_STORAGE = 'no_storage';
    public const UNREADABLE = 'unreadable';

    public const NO_COUNTRY = 'No country given';
    public const ELSEWHERE  = 'Everywhere else';

    /** @var \Closure(): string Today in the site's time zone, Y-m-d. */
    private \Closure $today;

    private bool $isOwnedSchema;

    /** @var array<string, array<string, mixed>> Per selection key: the read, kept for the request. */
    private array $reads = [];

    /** @param (\Closure(): int)|null $now The time now, as a Unix timestamp (tests fix it); the date is the site's. */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?\Closure $now = null,
    ) {
        $now  ??= static fn(): int => time();
        $zone   = new \DateTimeZone(SiteClock::zoneName((string) $this->config->get('timezone', 'UTC')));
        $this->today         = static fn(): string => (new \DateTimeImmutable('@' . $now()))->setTimezone($zone)->format('Y-m-d');
        $this->isOwnedSchema = (string) $this->config->get('enth_table_prefix', '') === '';
    }

    // -----------------------------------------------------------------------
    // The three cards
    // -----------------------------------------------------------------------

    /**
     * Approved memberships by join month. $months: 12, 24, or null for all time (from
     * the oldest usable date). The window ends with this month so far. Every month is
     * there, 0 included, and baseline + months + undated = approved, always.
     *
     * @return array{months: array<string, int>, baseline: int, undated: int, approved: int, first: string, last: string, not_counted: array<string, list<int>>}
     */
    public function growth(?int $listingId, ?int $months): array
    {
        $read  = $this->read($listingId);
        $today = ($this->today)();
        $byDay = [];
        $undated  = 0;
        $approved = 0;

        foreach ($read['listings'] as $row) {
            if ($row['state'] !== self::COUNTED) {
                continue;
            }
            $table     = $read['tables'][$row['table']];
            $approved += $table['approved'];
            foreach ($table['dates'] as $date => $count) {
                if (self::usable((string) $date, $today)) {
                    $byDay[(string) $date] = ($byDay[(string) $date] ?? 0) + $count;
                } else {
                    $undated += $count;
                }
            }
            $undated += $table['approved'] - array_sum($table['dates']);
        }

        $thisMonth = substr($today, 0, 7);
        if ($months === null) {
            $firstDay = $byDay === [] ? $thisMonth : substr(min(array_keys($byDay)), 0, 7);
        } else {
            $firstDay = self::monthsBefore($thisMonth, max(1, $months) - 1);
        }

        $series = [];
        for ($month = $firstDay; $month <= $thisMonth; $month = self::monthsBefore($month, -1)) {
            $series[$month] = 0;
        }
        $baseline = 0;
        foreach ($byDay as $date => $count) {
            $month = substr($date, 0, 7);
            if (isset($series[$month])) {
                $series[$month] += $count;
            } else {
                $baseline += $count;
            }
        }

        return [
            'months'      => $series,
            'baseline'    => $baseline,
            'undated'     => $undated,
            'approved'    => $approved,
            'first'       => $firstDay,
            'last'        => $thisMonth,
            'not_counted' => $read['not_counted'],
        ];
    }

    /**
     * Approved memberships by country: spellings merged ignoring case and surrounding
     * spaces, each shown in its most common spelling (ties: alphabetically first), the
     * top $top, then "Everywhere else". Blank, spaces and NULL are "No country given".
     * The buckets add up to the approved memberships. distinct: how many countries in
     * all, the ones in "Everywhere else" included (the page's "from 11 countries").
     *
     * @return array{rows: list<array{country: string, count: int}>, elsewhere: int, none: int, approved: int, distinct: int, not_counted: array<string, list<int>>}
     */
    public function countries(?int $listingId, int $top = 12): array
    {
        $read     = $this->read($listingId);
        $merged   = [];
        $none     = 0;
        $approved = 0;

        foreach ($read['listings'] as $row) {
            if ($row['state'] !== self::COUNTED) {
                continue;
            }
            $table     = $read['tables'][$row['table']];
            $approved += $table['approved'];
            [$byKey, $noCountry] = self::mergeCountries($table['countries']);
            $none += $noCountry;
            foreach ($byKey as $key => $spellings) {
                foreach ($spellings as $spelling => $count) {
                    $merged[$key][$spelling] = ($merged[$key][$spelling] ?? 0) + $count;
                }
            }
        }

        $rows = [];
        foreach ($merged as $spellings) {
            $rows[] = ['country' => self::shownSpelling($spellings), 'count' => array_sum($spellings)];
        }
        usort($rows, static fn(array $a, array $b): int => [$b['count'], $a['country']] <=> [$a['count'], $b['country']]);

        $shown     = array_slice($rows, 0, max(0, $top));
        $elsewhere = array_sum(array_column(array_slice($rows, max(0, $top)), 'count'));

        return ['rows' => $shown, 'elsewhere' => $elsewhere, 'none' => $none, 'approved' => $approved, 'distinct' => count($rows), 'not_counted' => $read['not_counted']];
    }

    /**
     * Each selected listing, and breakdowns of the set by status, network and category.
     * A category is its network and its name together (two networks can each have a
     * "Movies"); a listing in two categories counts in both. Listings with none are
     * counted apart (no_category), never under a name a real category could have.
     *
     * @return array{rows: list<array<string, mixed>>, status: array<string, int>, network: array<string, int>, categories: list<array{network: string, name: string, count: int}>, no_category: int, not_counted: array<string, list<int>>}
     */
    public function listings(?int $listingId): array
    {
        $read     = $this->read($listingId);
        $listings = $read['selected'];
        $ids      = array_map(static fn(Listing $l): int => $l->id, $listings);
        $today    = ($this->today)();

        $lifecycle  = (new ListingLifecycleRepo($this->db))->getMapForListings($ids);
        $approvedBy = (new ListingSettingsRepo($this->db))->getAllApprovedBy();
        $listingRepo = new ListingRepo($this->db, $this->config);
        $categoryMap = $listingRepo->getCategoryDataByListingIds($ids);

        $rows = [];
        $status = ['past' => 0, 'upcoming' => 0, 'troubled' => 0, 'current' => 0];
        $network = ['TFL' => 0, 'TAFL' => 0, 'none' => 0];
        $categories = [];
        $noCategory = 0;

        foreach ($listings as $listing) {
            $row   = $read['listings'][$listing->id];
            $state = self::statusOf($listing, $lifecycle[$listing->id] ?? null);
            $status[$state]++;

            $net = strtoupper($approvedBy[$listing->id] ?? '');
            $net = in_array($net, ['TFL', 'TAFL'], true) ? $net : 'none';
            $network[$net]++;

            $items = $categoryMap !== null
                ? ($categoryMap[$listing->id] ?? [])
                : $listingRepo->getCatItems($listing->catid, $listing->categoryId);
            $own = [];
            foreach ($items as $item) {
                $category = ['network' => (string) $item['network'], 'name' => (string) $item['name']];
                $own[$category['network'] . "\0" . $category['name']] = $category;
            }
            if ($own === []) {
                $noCategory++;
            }
            foreach ($own as $key => $category) {
                $categories[$key] ??= $category + ['count' => 0];
                $categories[$key]['count']++;
            }

            $entry = [
                'id'          => $listing->id,
                'title'       => $listing->title,
                'state'       => $row['state'],
                'reason'      => $row['reason'],
                'table'       => $row['table'],
                'shared_with' => $row['shared_with'],
                'approved'    => null,
                'pending'     => null,
                'newest'      => null,
                'countries'   => null,
                'status'      => $state,
                'network'     => $net,
                'categories'  => array_values($own),
            ];
            if ($row['state'] === self::COUNTED) {
                $table              = $read['tables'][$row['table']];
                $entry['approved']  = $table['approved'];
                $entry['pending']   = $table['pending'];
                $usable             = array_filter(array_keys($table['dates']), static fn($d): bool => self::usable((string) $d, $today));
                $entry['newest']    = $usable === [] ? null : (string) max($usable);
                $entry['countries'] = count(self::mergeCountries($table['countries'])[0]);
            }
            $rows[] = $entry;
        }

        $categories = array_values($categories);
        usort($categories, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['network'], $b['network']));

        return ['rows' => $rows, 'status' => $status, 'network' => $network, 'categories' => $categories, 'no_category' => $noCategory, 'not_counted' => $read['not_counted']];
    }

    // -----------------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------------

    /**
     * The selected listings and their member tables, read once per selection.
     *
     * @return array{selected: list<Listing>, listings: array<int, array{state: string, table: string, reason: string, shared_with: list<int>}>, tables: array<string, array{approved: int, pending: int, dates: array<string, int>, countries: array<string, int>}>, not_counted: array<string, list<int>>}
     */
    private function read(?int $listingId): array
    {
        $key = $listingId === null ? 'all' : (string) $listingId;
        if (isset($this->reads[$key])) {
            return $this->reads[$key];
        }

        $repo     = new ListingRepo($this->db, $this->config);
        $selected = $listingId === null
            ? $repo->getAll()
            : array_values(array_filter([$repo->getById($listingId)]));

        // Which table each listing names, and which can be read.
        $this->db->forgetTables();
        $listings = [];
        $toRead   = [];
        foreach ($selected as $listing) {
            // As stored, like MemberRepo::hasTable(): " moon " isn't a table name.
            $prefix = $listing->dbprefix;
            $row    = ['state' => self::NO_STORAGE, 'table' => '', 'reason' => '', 'shared_with' => []];
            if ($prefix !== '' && preg_match('/^[a-zA-Z0-9_]+$/', $prefix) === 1) {
                $table        = $repo->physicalMemberTable($prefix);
                $row['table'] = $table;
                try {
                    if ($this->db->tableExists($table)) {
                        $row['state']   = self::COUNTED;
                        $toRead[$table] = true;
                    }
                } catch (\Throwable $e) {
                    $row['state']  = self::UNREADABLE;
                    $row['reason'] = self::reason($e);
                }
            }
            $listings[$listing->id] = $row;
        }

        // Sharing is a table every listing here names, ignoring case (as Delete Listing
        // and Change Table Prefix decide it): other listings outside the selection count too.
        $allByTable = [];
        foreach ($listingId === null ? $selected : $repo->getAll() as $listing) {
            $prefix = $listing->dbprefix;
            if ($prefix !== '' && preg_match('/^[a-zA-Z0-9_]+$/', $prefix) === 1) {
                $allByTable[strtolower($repo->physicalMemberTable($prefix))][] = $listing->id;
            }
        }
        foreach ($listings as $id => $row) {
            if ($row['table'] !== '') {
                $listings[$id]['shared_with'] = array_values(array_diff($allByTable[strtolower($row['table'])] ?? [], [$id]));
            }
        }

        // The reads, in chunks; a failing chunk is read again table by table.
        $tables = [];
        $failed = [];
        foreach (array_chunk(array_keys($toRead), self::CHUNK) as $chunk) {
            try {
                $tables += $this->readTables($chunk);
            } catch (\Throwable) {
                foreach ($chunk as $table) {
                    try {
                        $tables += $this->readTables([$table]);
                    } catch (\Throwable $e) {
                        $failed[$table] = self::reason($e);
                    }
                }
            }
        }
        foreach ($listings as $id => $row) {
            if ($row['state'] === self::COUNTED && isset($failed[$row['table']])) {
                $listings[$id]['state']  = self::UNREADABLE;
                $listings[$id]['reason'] = $failed[$row['table']];
            }
        }

        $notCounted = [self::NO_STORAGE => [], self::UNREADABLE => []];
        foreach ($listings as $id => $row) {
            if ($row['state'] !== self::COUNTED) {
                $notCounted[$row['state']][] = $id;
            }
        }

        return $this->reads[$key] = ['selected' => $selected, 'listings' => $listings, 'tables' => $tables, 'not_counted' => $notCounted];
    }

    /**
     * Counts, join dates and countries for these tables in ONE statement (a UNION ALL
     * of one grouped read per table), so they all come from the same moment: a member
     * approved while the page is read can't be in one total and missing from another.
     * Rows are grouped by approved/pending, join day and exact country. Throws when it
     * fails.
     *
     * @param list<string> $tables
     * @return array<string, array{approved: int, pending: int, dates: array<string, int>, countries: array<string, int>}>
     */
    private function readTables(array $tables): array
    {
        [$approvedWhere, $pendingWhere] = $this->isOwnedSchema
            ? ['pending = 0', 'pending = 1']
            : ['approved = 1', 'approved = 0'];
        $country = $this->db->isSqlite() ? 'country COLLATE BINARY' : 'CAST(country AS BINARY)';
        $day     = 'SUBSTR(CAST(added AS CHAR), 1, 10)';
        $state   = "CASE WHEN {$approvedWhere} THEN 'a' WHEN {$pendingWhere} THEN 'p' ELSE 'o' END";

        $found = [];
        foreach ($tables as $table) {
            $this->db->validatePrefix($table);
            $found[$table] = ['approved' => 0, 'pending' => 0, 'dates' => [], 'countries' => []];
        }

        $stmt = $this->db->prepare(implode(' UNION ALL ', array_map(
            static fn(string $t): string => "SELECT '{$t}' AS t, {$state} AS s, {$day} AS d, {$country} AS c, COUNT(*) AS n"
                . " FROM `{$t}` GROUP BY {$state}, {$day}, {$country}",
            $tables,
        )));
        $stmt->execute();

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $table = (string) $row['t'];
            $count = (int) $row['n'];
            if ($row['s'] === 'p') {
                $found[$table]['pending'] += $count;
                continue;
            }
            if ($row['s'] !== 'a') {
                continue;
            }
            $found[$table]['approved'] += $count;
            if ($row['d'] !== null) {
                $found[$table]['dates'][(string) $row['d']] = ($found[$table]['dates'][(string) $row['d']] ?? 0) + $count;
            }
            $spelling = $row['c'] === null ? "\0" : (string) $row['c'];
            $found[$table]['countries'][$spelling] = ($found[$table]['countries'][$spelling] ?? 0) + $count;
        }

        return $found;
    }

    // -----------------------------------------------------------------------
    // Small rules
    // -----------------------------------------------------------------------

    /** A real calendar date, not after today. */
    private static function usable(string $date, string $today): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $date <= $today;
    }

    /** "YYYY-MM" $n months before $month (negative: after). */
    private static function monthsBefore(string $month, int $n): string
    {
        [$year, $mon] = array_map('intval', explode('-', $month));
        $index = $year * 12 + ($mon - 1) - $n;

        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    /**
     * Exact spellings merged by their trimmed, lowercased form; "\0" (NULL), blank and
     * spaces only go to the second value.
     *
     * @param array<string, int> $spellings
     * @return array{0: array<string, array<string, int>>, 1: int}
     */
    private static function mergeCountries(array $spellings): array
    {
        $merged = [];
        $none   = 0;
        foreach ($spellings as $spelling => $count) {
            $trimmed = $spelling === "\0" ? '' : trim(preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', (string) $spelling) ?? (string) $spelling);
            if ($trimmed === '') {
                $none += $count;
                continue;
            }
            $key = mb_strtolower($trimmed, 'UTF-8');
            $merged[$key][$trimmed] = ($merged[$key][$trimmed] ?? 0) + $count;
        }

        return [$merged, $none];
    }

    /** @param array<string, int> $spellings The most common; ties: alphabetically first. */
    private static function shownSpelling(array $spellings): string
    {
        uksort($spellings, static fn($a, $b): int => [$spellings[$b], (string) $a] <=> [$spellings[$a], (string) $b]);

        return (string) array_key_first($spellings);
    }

    private static function statusOf(Listing $listing, ?string $lifecycle): string
    {
        return match (true) {
            $lifecycle !== null && $lifecycle !== '' => 'past',
            $listing->upcoming                        => 'upcoming',
            $listing->trouble                         => 'troubled',
            default                                   => 'current',
        };
    }

    private static function reason(\Throwable $e): string
    {
        $code = $e instanceof \PDOException && is_array($e->errorInfo) ? (string) ($e->errorInfo[1] ?? $e->errorInfo[0] ?? '') : '';

        return $code !== '' ? 'database error ' . $code : 'database error';
    }
}
