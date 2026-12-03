<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import Members' reading and saving: works out what a member table from an uploaded
 .sql file holds, and adds its members to one listing on either member-table layout.
 Kept out of ImportMembersController so it can be tested.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Models\AdditionalField;
use Luster\Models\Listing;
use Luster\Repositories\MemberRepo;
use Luster\Support\FieldColumnMap;
use Luster\Support\MemberAddressBusy;
use Luster\Support\MemberAddressHandover;
use Luster\Support\MemberAddressLock;
use Luster\Support\RequiredColumns;

/**
 * What it reads. A file's member table is one of these, told apart by its column names
 * (any capitals):
 *  - Listing Admin: mEmail, mName, mCountry, mURL, mPending, mPassword, mVisible, mAdd.
 *  - Enthusiast: email, name, country, url, password, showemail, showurl, added, and a
 *    status column: `pending` (0 approved, 1 pending, 2 rejected) on the layout with no
 *    prefix, or `approved` (1 approved, 0 pending) on the enth_ layout.
 * A table with no status column is taken as all approved.
 *
 * Extra fields come over when the file has a column for the listing's field, found by
 * FieldColumnMap as FieldRepo finds a member table's (`additional_mood` in an enth_
 * file; `mood`, or `additional_mood` if no field claims that name, in any other), and
 * the listing's member table has a column for that field (FieldRepo::fieldColumns()).
 * Listing Admin keeps its extra fields packed in mExtra, which this can't read, so
 * that column is listed as left out.
 *
 * How it saves. Every member goes in through MemberRepo, so the table name and the
 * status columns are the listing's own layout's. On the enth_ layout nothing in the
 * table stops a second row with the same email, so each address is checked under its
 * MemberAddressLock and written in the same hold, the way Add Member does it. A member
 * already in the listing, in any status, is left alone. A rejected member is only
 * brought over where the listing has a Rejected tab (the layout with no prefix).
 *
 * Under the lock, the same rules as the import wizard's members steps (ImportLocks,
 * MemberImportWrite): the "already here?" read is strict (a failed one counts that row
 * as failed, nothing cleared or added); someone new gets Join's clean start first; a
 * busy address counts that row as busy; one row's trouble never stops the rest. It takes
 * no run lock: it only adds rows to one listing's existing table, and never decides
 * which member tables are free.
 */
final class MemberFileImport
{
    public const APPROVED = 'approved';
    public const PENDING  = 'pending';
    public const REJECTED = 'rejected';

    /**
     * Luster's member columns, and the file columns that fill them, in the order tried.
     * Listing Admin's first name is its real one; the others are what this tool used
     * to look for, kept so nothing that matched before stops matching.
     */
    private const LISTING_ADMIN_COLUMNS = [
        'email'     => ['mEmail'],
        'name'      => ['mName'],
        'country'   => ['mCountry'],
        'url'       => ['mURL'],
        'password'  => ['mPassword'],
        'showemail' => ['mVisible', 'mShowEmail'],
        'showurl'   => ['mShowUrl'],
        'added'     => ['mAdd', 'mAdded'],
    ];

    private const ENTHUSIAST_COLUMNS = [
        'email'     => ['email'],
        'name'      => ['name'],
        'country'   => ['country'],
        'url'       => ['url'],
        'password'  => ['password'],
        'showemail' => ['showemail'],
        'showurl'   => ['showurl'],
        'added'     => ['added'],
    ];

    /** File columns that hold nothing to bring over, so they're never called left out. */
    private const NOTHING_TO_BRING = ['id', 'mid', 'updated'];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly MemberAddressLock $lock,
    ) {}

    // -----------------------------------------------------------------------
    // Reading the file
    // -----------------------------------------------------------------------

    /**
     * What a table from the file holds, or null when it isn't a member table (it needs
     * an email and a name column).
     *
     * Every column name returned is the file's own spelling of one of the names above,
     * so it's letters only and safe to put in a query in backticks.
     *
     * @param list<string> $columns The table's column names.
     * @return array{format: string, columns: array<string, string>, status: ?array{column: string, means: string}, listing_column: ?string}|null
     *         columns:        Luster column => file column, only the ones found.
     *         status:         the file's status column, and whether it says 'pending' or 'approved'.
     *         listing_column: Listing Admin's fNiq, the listing each member belongs to: its
     *                         central members table holds every listing's members, so the
     *                         owner picks which listing's to bring over. Null otherwise.
     */
    public static function detect(array $columns): ?array
    {
        $byLower = [];
        foreach ($columns as $column) {
            $byLower[strtolower((string) $column)] ??= (string) $column;
        }

        foreach (['listing_admin' => self::LISTING_ADMIN_COLUMNS, 'enthusiast' => self::ENTHUSIAST_COLUMNS] as $format => $names) {
            $found = [];
            foreach ($names as $lusterColumn => $candidates) {
                foreach ($candidates as $candidate) {
                    if (isset($byLower[strtolower($candidate)])) {
                        $found[$lusterColumn] = $byLower[strtolower($candidate)];
                        break;
                    }
                }
            }
            if (!isset($found['email'], $found['name'])) {
                continue;
            }

            $status = null;
            if ($format === 'listing_admin' && isset($byLower['mpending'])) {
                $status = ['column' => $byLower['mpending'], 'means' => self::PENDING];
            } elseif ($format === 'enthusiast' && isset($byLower['pending'])) {
                $status = ['column' => $byLower['pending'], 'means' => self::PENDING];
            } elseif ($format === 'enthusiast' && isset($byLower['approved'])) {
                $status = ['column' => $byLower['approved'], 'means' => self::APPROVED];
            }

            $listingColumn = $format === 'listing_admin' ? ($byLower['fniq'] ?? null) : null;

            return ['format' => $format, 'columns' => $found, 'status' => $status, 'listing_column' => $listingColumn];
        }

        return null;
    }

    /**
     * Which of a file's member tables (detect() said yes to each) to use first: the first
     * whose name doesn't have "kim" in it, since a KIM table has an email and a name too
     * but holds sign-ups, not members; the first of them all when every name does. The
     * preview lets the owner pick another.
     *
     * @param list<string|int> $tables Non-empty, in the file's order (an all-digit name may come as an int).
     */
    public static function likeliestMembersTable(array $tables): string
    {
        foreach ($tables as $table) {
            if (!str_contains(strtolower((string) $table), 'kim')) {
                return (string) $table;
            }
        }

        return (string) $tables[0];
    }

    /**
     * A row's status from its status column's value.
     *
     * A pending column: 0 is approved, 2 is rejected (Enthusiast's layout with no
     * prefix), anything else is pending. An approved column: 1 is approved, anything
     * else is pending. No status column: approved.
     *
     * @param array{column: string, means: string}|null $status
     */
    public static function statusFrom(mixed $value, ?array $status): string
    {
        if ($status === null) {
            return self::APPROVED;
        }

        $number = is_numeric($value) ? (int) $value : null;
        if ($status['means'] === self::APPROVED) {
            return $number === 1 ? self::APPROVED : self::PENDING;
        }

        return match ($number) {
            0       => self::APPROVED,
            2       => self::REJECTED,
            default => self::PENDING,
        };
    }

    /**
     * Which of the listing's extra fields the file can fill, and which file columns
     * won't come over at all.
     *
     * @param AdditionalField[]      $fields       Every definition on the listing.
     * @param array<string, ?string> $fieldColumns FieldRepo::fieldColumns() for those fields.
     * @param array{columns: array<string, string>, status: ?array{column: string, means: string}} $detected
     * @param list<string>           $fileColumns  Every column of the file's member table.
     * @return array{fields: array<string, array{source: string, target: string, label: string}>,
     *               no_column: list<string>, left_out: list<string>}
     *         fields:    field name => the file column, the member table column and its label.
     *         no_column: labels of fields the file has answers for but the listing has no column for.
     *         left_out:  file columns that won't come over.
     */
    public static function planFields(array $fields, array $fieldColumns, array $detected, array $fileColumns): array
    {
        $used = array_map('strtolower', array_values($detected['columns']));
        if ($detected['status'] !== null) {
            $used[] = strtolower($detected['status']['column']);
        }
        // Which listing a member belongs to picks the rows, so it isn't "left out".
        if (($detected['listing_column'] ?? null) !== null) {
            $used[] = strtolower((string) $detected['listing_column']);
        }

        $byLower = [];
        foreach ($fileColumns as $column) {
            $byLower[strtolower((string) $column)] ??= (string) $column;
        }

        // Which file column holds each field's answers is the same question FieldRepo
        // answers for a member table, so it gets the same answer: FieldColumnMap, run on
        // the file's columns. A file with an `approved` column is from the enth_ layout,
        // where a field's column is always additional_{name}. Any other file is read as
        // the layout with no prefix: a column named exactly like a field is that field's
        // first, and additional_{name} only when no field is named that. So a field
        // "fave" can never take the column of a field called "additional_fave", whatever
        // order the fields are in.
        $fileIsEnth = $detected['status'] !== null && $detected['status']['means'] === self::APPROVED;
        $sources    = FieldColumnMap::resolve($fields, $fileColumns, !$fileIsEnth);

        $plan     = [];
        $noColumn = [];
        foreach ($fields as $field) {
            $name   = (string) $field->name;
            $source = $sources[$name] ?? null;
            // A member detail or the status column is never also a field's answer.
            if ($source === null || in_array(strtolower($source), $used, true)) {
                continue;
            }

            $used[] = strtolower($source);
            $target = $fieldColumns[$name] ?? null;
            if ($target === null) {
                $noColumn[] = $field->displayName();
                continue;
            }
            $plan[$name] = ['source' => $source, 'target' => (string) $target, 'label' => $field->displayName()];
        }

        $leftOut = [];
        foreach ($byLower as $lower => $column) {
            if (!in_array($lower, $used, true) && !in_array($lower, self::NOTHING_TO_BRING, true)) {
                $leftOut[] = $column;
            }
        }

        return ['fields' => $plan, 'no_column' => $noColumn, 'left_out' => $leftOut];
    }

    // -----------------------------------------------------------------------
    // Saving
    // -----------------------------------------------------------------------

    /**
     * Adds the file's members to the listing.
     *
     * Each row is on its own: one that can't be saved is counted and the rest go on.
     *
     * @param array{columns: array<string, string>, status: ?array{column: string, means: string}} $detected
     * @param array<string, array{source: string, target: string, label: string}> $fieldPlan planFields()'s 'fields'.
     * @param iterable<array<string|int, mixed>> $rows The file's member rows.
     * @return array{imported: int, existing: int, no_email: int, rejected: int, busy: int, failed: int}
     *         existing: already in the listing. rejected: rejected members left out because
     *         the listing has no Rejected tab. busy: the address was in use just then.
     *         failed: the database refused the row (logged).
     * @throws \Luster\Support\MemberStorageUnavailable if the listing has no member table. Nothing was saved.
     * @throws \RuntimeException if the member table's columns can't be read. Nothing was saved.
     */
    public function run(Listing $listing, array $detected, array $fieldPlan, iterable $rows): array
    {
        $memberRepo = new MemberRepo($this->db, $this->config);
        $memberRepo->requireTable($listing->dbprefix);

        // Only columns the member table really has are written: an older table can be
        // missing one, and naming it would refuse every row.
        $table    = $memberRepo->tableNameFor($listing->dbprefix);
        $tableHas = [];
        foreach ($this->db->tableColumns($table) as $column) {
            $tableHas[strtolower($column['name'])] = true;
        }
        // And it can insist on a text column the file knows nothing about: each new member
        // gives that an empty string, as RequiredColumns does for listings, instead of every
        // row being refused.
        $required = RequiredColumns::missingFrom($this->db->pdo(), $table, []);

        $handover = new MemberAddressHandover($this->db, $this->config);
        $columns  = $detected['columns'];
        $counts   = ['imported' => 0, 'existing' => 0, 'no_email' => 0, 'rejected' => 0, 'busy' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            $email = strtolower(trim((string) ($row[$columns['email']] ?? '')));
            if ($email === '') {
                $counts['no_email']++;
                continue;
            }

            $status = self::statusFrom(
                $detected['status'] !== null ? ($row[$detected['status']['column']] ?? null) : null,
                $detected['status'],
            );
            if ($status === self::REJECTED && !$memberRepo->supportsRejectedState()) {
                $counts['rejected']++;
                continue;
            }

            $data = $this->memberRow($row, $email, $columns, $tableHas)
                + $this->statusColumns($memberRepo, $status);
            foreach ($fieldPlan as $field) {
                $data[$field['target']] = (string) ($row[$field['source']] ?? '');
            }
            $given = array_change_key_case($data, CASE_LOWER);
            foreach ($required as $column) {
                if (!array_key_exists(strtolower($column), $given)) {
                    $data[$column] = '';
                }
            }

            try {
                $added = $this->lock->run(
                    [[$listing->id, $email]],
                    static function () use ($memberRepo, $handover, $listing, $email, $data): bool {
                        if ($memberRepo->getByEmail($listing->dbprefix, $email) !== null) {
                            return false;
                        }
                        // Links left by whoever had this address before mustn't work on the new member.
                        $handover->clear($listing->id, $listing->dbprefix, $email);
                        $memberRepo->insert($listing->dbprefix, $data);
                        return true;
                    },
                );
                $counts[$added ? 'imported' : 'existing']++;
            } catch (MemberAddressBusy) {
                $counts['busy']++;
            } catch (\RuntimeException $e) {
                // PDOException is a RuntimeException: a refused row (too long, a strict
                // server's rule) or a failed read. The rest of the file still goes in.
                error_log('[Luster] Import Members: saving ' . $email . ' to listing #' . $listing->id . ' failed: ' . $e->getMessage());
                $counts['failed']++;
            }
        }

        return $counts;
    }

    /**
     * The member's own columns from a file row, only those the member table has.
     *
     * @param array<string|int, mixed> $row
     * @param array<string, string>    $columns  Luster column => file column.
     * @param array<string, true>      $tableHas The member table's columns, lowercased.
     * @return array<string, mixed>
     */
    private function memberRow(array $row, string $email, array $columns, array $tableHas): array
    {
        $text = static fn(string $key): string => isset($columns[$key]) ? trim((string) ($row[$columns[$key]] ?? '')) : '';

        $values = [
            'email'    => $email,
            'name'     => $text('name'),
            'country'  => \Luster\Core\Countries::canonical($text('country')),
            'url'      => $text('url'),
            // Copied as it is: an old MD5 password still signs in and is rehashed then.
            'password' => isset($columns['password']) ? (string) ($row[$columns['password']] ?? '') : '',
            // No choice in the file means nobody agreed to show their email.
            'showemail' => isset($columns['showemail']) ? (int) ($row[$columns['showemail']] ?? 0) : 0,
            // Listing Admin has no such choice; the import wizard shows their URLs too.
            'showurl'  => isset($columns['showurl']) ? (int) ($row[$columns['showurl']] ?? 1) : 1,
            // Old servers stored 0000-00-00 for "no date", which a strict server refuses,
            // so it's no date, as the import wizard makes it. A file with no date column
            // gets today.
            'added'    => isset($columns['added']) ? ImportDate::normalize($row[$columns['added']] ?? null) : date('Y-m-d H:i:s'),
        ];

        // Email and name always go in: a table without them isn't a member table.
        return array_filter(
            $values,
            static fn(string $column): bool => in_array($column, ['email', 'name'], true) || isset($tableHas[$column]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return array<string, mixed> The listing's own layout's columns for $status. */
    private function statusColumns(MemberRepo $memberRepo, string $status): array
    {
        return match ($status) {
            self::APPROVED => $memberRepo->approvedColumns(),
            self::PENDING  => $memberRepo->pendingJoinColumns(),
            // Only the layout with no prefix has a rejected state (run() checks
            // supportsRejectedState() first), and there it's pending = 2.
            self::REJECTED => ['pending' => 2],
        };
    }
}
