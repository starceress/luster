<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Repository for the lstr_rules table. Each listing has at most one rule
 set (enforced by a UNIQUE key on fanlisting_id). Provides reads for the
 admin index (listings joined with rule status), upsert with automatic
 version bumping when the body changes, bulk enable/disable/delete, and
 hydration of RuleSet value objects.
*/

declare(strict_types=1);

namespace Luster\Addons\Rules;

use Luster\Core\Database;
use Luster\Support\TemplateCheck\TemplateCheckRevision;

/**
 * Data access for the Rules add-on.
 *
 * One row per listing in lstr_rules (UNIQUE on fanlisting_id).
 */
final class RulesRepo
{
    private bool $choiceColumns = false;

    public function __construct(private readonly Database $db) {}

    // -------------------------------------------------------------------------
    // Reads
    // -------------------------------------------------------------------------

    /**
     * Returns every listing's subject name for use in autocomplete datalists.
     *
     * @return string[]
     */
    public function getSubjects(): array
    {
        $stmt = $this->db->prepare(
            'SELECT `subject` FROM `owned` ORDER BY `subject` ASC'
        );
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** Returns the rule set for a listing, or null if none exists. */
    public function getForListing(int $listingId): ?RuleSet
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM `lstr_rules` WHERE `fanlisting_id` = :id'
        );
        $stmt->execute(['id' => $listingId]);
        $row = $stmt->fetch();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Returns all listings joined with their rules status, optionally filtered.
     *
     * @param string $search Filter by subject name (substring, case-insensitive).
     * @param string $type   Filter by listing type ('', 'listing', 'shrine', …).
     * @return array<int,array{listing_id:int,listing_title:string,listing_subject:string,listing_type:string,rules_id:int|null,rules_enabled:bool|null,rules_version:int|null,rules_updated_at:string|null}>
     */
    public function getAllWithListings(
        string $sort   = 'subject',
        string $dir    = 'asc',
        string $search = '',
        string $type   = '',
    ): array {
        $orderCol = match ($sort) {
            'id'         => 'o.listingid',
            'updated_at' => 'r.updated_at',
            default      => 'o.subject',
        };
        $orderDir = $dir === 'desc' ? 'DESC' : 'ASC';

        $conditions = [];
        $binds      = [];

        if ($search !== '') {
            $conditions[] = 'o.subject LIKE :search';
            $binds['search'] = '%' . $search . '%';
        }

        if ($type !== '') {
            $conditions[] = "COALESCE(NULLIF(s.listing_type, ''), 'listing') = :type";
            $binds['type'] = $type;
        }

        $where = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';

        $stmt = $this->db->prepare(
            "SELECT
                o.listingid                                   AS listing_id,
                o.title                                       AS listing_title,
                o.subject                                     AS listing_subject,
                COALESCE(NULLIF(s.listing_type, ''), 'listing') AS listing_type,
                r.id                                 AS rules_id,
                r.enabled                            AS rules_enabled,
                r.version                            AS rules_version,
                r.updated_at                         AS rules_updated_at
             FROM `owned` o
             LEFT JOIN `lstr_rules` r ON r.fanlisting_id = o.listingid
             LEFT JOIN `lstr_fanlisting_settings` s ON s.fanlisting_id = o.listingid
             {$where}
             ORDER BY {$orderCol} {$orderDir}"
        );
        $stmt->execute($binds);

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[] = [
                'listing_id'       => (int)    $row['listing_id'],
                'listing_title'    => (string) $row['listing_title'],
                'listing_subject'  => (string) $row['listing_subject'],
                'listing_type'     => (string) $row['listing_type'],
                'rules_id'         => $row['rules_id']   !== null ? (int)  $row['rules_id']   : null,
                'rules_enabled'    => $row['rules_enabled'] !== null ? (bool) $row['rules_enabled'] : null,
                'rules_version'    => $row['rules_version'] !== null ? (int)  $row['rules_version'] : null,
                'rules_updated_at' => $row['rules_updated_at'] !== null ? (string) $row['rules_updated_at'] : null,
            ];
        }

        return $rows;
    }

    // -------------------------------------------------------------------------
    // Writes
    // -------------------------------------------------------------------------

    /**
     * Whether two rules texts say the same thing, so saving one over the other keeps the
     * version (and with it every fan's agreement). Spaces around the whole text and the
     * kind of line ending don't count: a browser always posts CRLF, while a body that
     * came from an import, a template pack or a migration may hold LF. Used by upsert()
     * here and by the Global Rules Template's save.
     */
    public static function sameText(string $a, string $b): bool
    {
        $normalise = static fn (string $text): string => trim(str_replace(["\r\n", "\r"], "\n", $text));

        return $normalise($a) === $normalise($b);
    }

    /**
     * Create or update a rule set for a listing.
     * Bumps the version if the body has changed (sameText()).
     *
     * Every value is required, the listing's choice ($useGlobal) and whether fans must
     * agree ($askAgreement) included, so a caller can't drop them by leaving one out: a
     * caller with nothing to change passes the saved row's values back. On a table
     * Migration 119 hasn't reached yet, those two aren't written (the columns aren't
     * there; every row then means Custom with agreement).
     */
    public function upsert(
        int $listingId,
        string $body,
        bool $enabled,
        string $gateType,
        string $gateLabel,
        bool $useGlobal,
        bool $askAgreement,
    ): void {
        TemplateCheckRevision::withBump($this->db, function () use ($listingId, $body, $enabled, $gateType, $gateLabel, $useGlobal, $askAgreement): void {
            $existing = $this->getForListing($listingId);
            $choice   = $this->hasChoiceColumns();

            if ($existing === null) {
                $stmt = $this->db->prepare(
                    'INSERT INTO `lstr_rules`
                        (`fanlisting_id`, `body`, `enabled`, `gate_type`, `gate_label`'
                        . ($choice ? ', `use_global`, `ask_agreement`' : '') . ', `version`, `updated_at`)
                     VALUES
                        (:fid, :body, :enabled, :gate_type, :gate_label'
                        . ($choice ? ', :use_global, :ask_agreement' : '') . ', 1, NOW())'
                );
                $stmt->execute([
                    'fid'        => $listingId,
                    'body'       => $body,
                    'enabled'    => $enabled ? 1 : 0,
                    'gate_type'  => $gateType,
                    'gate_label' => $gateLabel,
                ] + ($choice ? ['use_global' => $useGlobal ? 1 : 0, 'ask_agreement' => $askAgreement ? 1 : 0] : []));
                return;
            }

            // Bump version only when body content changes — enabled state and
            // gate settings do not invalidate existing fan agreements.
            $bumpVersion = !self::sameText($body, $existing->body);

            // Two static statements (rather than a CASE WHEN keyed off a bound
            // parameter) avoid PDO's string-vs-integer comparison pitfalls across
            // MySQL and SQLite — both bind the same set of named parameters.
            $versionExpr = $bumpVersion ? '`version` + 1' : '`version`';

            $stmt = $this->db->prepare(
                'UPDATE `lstr_rules`
                 SET `body`       = :body,
                     `enabled`    = :enabled,
                     `gate_type`  = :gate_type,
                     `gate_label` = :gate_label,'
                     . ($choice ? ' `use_global` = :use_global, `ask_agreement` = :ask_agreement,' : '') . '
                     `version`    = ' . $versionExpr . ',
                     `updated_at` = NOW()
                 WHERE `fanlisting_id` = :fid'
            );
            $stmt->execute([
                'body'       => $body,
                'enabled'    => $enabled ? 1 : 0,
                'gate_type'  => $gateType,
                'gate_label' => $gateLabel,
                'fid'        => $listingId,
            ] + ($choice ? ['use_global' => $useGlobal ? 1 : 0, 'ask_agreement' => $askAgreement ? 1 : 0] : []));
        });
    }

    /**
     * Whether Migration 119 has added use_global and ask_agreement yet (or the add-on's
     * install() made the table with them). Only a yes is remembered, so the first save
     * after the migration runs writes them.
     */
    private function hasChoiceColumns(): bool
    {
        if (!$this->choiceColumns) {
            $columns = array_column($this->db->tableColumns('lstr_rules'), 'name');
            $this->choiceColumns = in_array('use_global', $columns, true) && in_array('ask_agreement', $columns, true);
        }

        return $this->choiceColumns;
    }

    /**
     * Delete rules for multiple listings by their listing ID.
     *
     * @param int[] $listingIds
     */
    public function bulkDelete(array $listingIds): int
    {
        return TemplateCheckRevision::withBump($this->db, function () use ($listingIds): int {
            if ($listingIds === []) {
                return 0;
            }
            $placeholders = implode(',', array_fill(0, count($listingIds), '?'));
            $stmt = $this->db->prepare(
                "DELETE FROM `lstr_rules` WHERE `fanlisting_id` IN ({$placeholders})"
            );
            $stmt->execute(array_values($listingIds));
            return (int) $stmt->rowCount();
        });
    }

    /**
     * Enable or disable rules for multiple listings by their listing ID.
     *
     * @param int[] $listingIds
     */
    public function bulkSetEnabled(array $listingIds, bool $enabled): int
    {
        return TemplateCheckRevision::withBump($this->db, function () use ($listingIds, $enabled): int {
            if ($listingIds === []) {
                return 0;
            }
            $placeholders = implode(',', array_fill(0, count($listingIds), '?'));
            $stmt = $this->db->prepare(
                "UPDATE `lstr_rules` SET `enabled` = ? WHERE `fanlisting_id` IN ({$placeholders})"
            );
            $stmt->execute(array_merge([$enabled ? 1 : 0], array_values($listingIds)));
            return (int) $stmt->rowCount();
        });
    }

    /**
     * The saved rows for these listings, by listing ID. A listing with no row isn't in it.
     *
     * @param int[] $listingIds
     * @return array<int, RuleSet>
     */
    public function getForListings(array $listingIds): array
    {
        if ($listingIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($listingIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT * FROM `lstr_rules` WHERE `fanlisting_id` IN ({$placeholders})"
        );
        $stmt->execute(array_values($listingIds));

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[(int) $row['fanlisting_id']] = $this->hydrate($row);
        }

        return $rows;
    }

    /**
     * Sets these listings to "Use the global rules": a listing's row is switched on with
     * use_global, its own text and gate settings kept for if it goes back to Custom; a
     * listing with no row gets one (no text of its own, asking to agree, the default
     * gate). Returns how many listings it set. Needs Migration 119's columns
     * (supportsChoice()); without them it sets nothing.
     *
     * @param int[] $listingIds
     */
    public function bulkUseGlobal(array $listingIds): int
    {
        return TemplateCheckRevision::withBump($this->db, function () use ($listingIds): int {
            if ($listingIds === [] || !$this->hasChoiceColumns()) {
                return 0;
            }

            $have = $this->getForListings($listingIds);
            $set  = $this->db->prepare(
                'UPDATE `lstr_rules` SET `enabled` = 1, `use_global` = 1 WHERE `fanlisting_id` = :fid'
            );
            $add  = $this->db->prepare(
                "INSERT INTO `lstr_rules`
                    (`fanlisting_id`, `body`, `enabled`, `gate_type`, `gate_label`, `use_global`, `ask_agreement`, `version`, `updated_at`)
                 VALUES (:fid, '', 1, 'checkbox', '', 1, 1, 1, NOW())"
            );

            $count = 0;
            foreach (array_unique(array_map('intval', $listingIds)) as $listingId) {
                if (isset($have[$listingId])) {
                    $set->execute(['fid' => $listingId]);
                } else {
                    try {
                        $add->execute(['fid' => $listingId]);
                    } catch (\PDOException) {
                        // A row arrived since the read above (another save): set that one.
                        $set->execute(['fid' => $listingId]);
                    }
                }
                $count++;
            }

            return $count;
        });
    }

    /** Whether the table has Migration 119's columns yet. The Global choice needs them. */
    public function supportsChoice(): bool
    {
        return $this->hasChoiceColumns();
    }

    /** Enables or disables the rule set for a single listing. */
    public function setEnabled(int $listingId, bool $enabled): void
    {
        TemplateCheckRevision::withBump($this->db, function () use ($listingId, $enabled): void {
            $stmt = $this->db->prepare(
                'UPDATE `lstr_rules` SET `enabled` = :enabled WHERE `fanlisting_id` = :fid'
            );
            $stmt->execute(['enabled' => $enabled ? 1 : 0, 'fid' => $listingId]);
        });
    }

    /** Deletes the rule set row for a listing. */
    public function delete(int $listingId): void
    {
        TemplateCheckRevision::withBump($this->db, function () use ($listingId): void {
            $stmt = $this->db->prepare(
                'DELETE FROM `lstr_rules` WHERE `fanlisting_id` = :fid'
            );
            $stmt->execute(['fid' => $listingId]);
        });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Hydrates a RuleSet from a database row.
     *
     * @param array<string,mixed> $row
     */
    private function hydrate(array $row): RuleSet
    {
        return new RuleSet(
            id:          (int)  $row['id'],
            fanlistingId:(int)  $row['fanlisting_id'],
            body:        (string) $row['body'],
            enabled:     (bool) $row['enabled'],
            version:     (int)  $row['version'],
            updatedAt:   (string) $row['updated_at'],
            gateType:    (string) ($row['gate_type']  ?? 'checkbox'),
            gateLabel:   (string) ($row['gate_label'] ?? ''),
            // Before Migration 119 these columns aren't there: Custom, asking to agree.
            useGlobal:    (bool) ($row['use_global']    ?? false),
            askAgreement: (bool) ($row['ask_agreement'] ?? true),
        );
    }
}
