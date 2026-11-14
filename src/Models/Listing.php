<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Value object for a fanlisting from the listing registry table. This is
 the central model — every listing has a title, subject, URL, email, and
 a member table reference (dbprefix). The fromRow() factory handles both
 Enthusiast schema variants transparently: the standard enth_fanlistings
 layout and the unprefixed "owned" table layout, mapping their different
 column names and status representations into a single consistent object.
*/

declare(strict_types=1);

namespace Luster\Models;

/**
 * Represents a single listing from the listing registry table.
 *
 * Supports two Enthusiast schema variants:
 *
 *   Standard (prefixed, enth_table_prefix = 'enth_'):
 *     Table: enth_fanlistings
 *     Columns: id, name, subject, dbprefix, email, url, category,
 *              additional_info, upcoming (bool), trouble (bool), listingtype
 *
 *   Unprefixed Enthusiast 3 (enth_table_prefix = ''):
 *     Table: owned
 *     Columns: listingid, title, subject, dbtable, email, url, catid (|N| fmt),
 *              additional (bare field names), status (2=active,1=upcoming,0=inactive),
 *              listingtype
 *
 * fromRow() transparently handles both; the $dbprefix property always holds
 * the member table name (whether from dbprefix or dbtable).
 * The $additionalInfo property holds the raw field definition string
 * (full pipe-delimited definitions OR bare field names — FieldRepo parses it).
 */
final class Listing
{
    public function __construct(
        public readonly int     $id,
        public readonly string  $title,
        public readonly string  $listingtype,
        public readonly int     $category,
        public readonly string  $subject,
        public readonly string  $url,
        public readonly string  $dbprefix,
        public readonly string  $email,
        public readonly string  $additionalInfo,
        /** True when the listing is in upcoming/pending state (not yet open to members). */
        public readonly bool    $upcoming,
        /** True when the listing is inactive/closed (trouble=1 in enth_, status=0 in owned). */
        public readonly bool    $trouble,
        /** Date the listing opened — from joined/opened/since column if present. */
        public readonly ?string $joined = null,
        /** Opened date as a dedicated property (same source as $joined). */
        public readonly ?string $opened = null,
        /** Luster category assignment from lstr_categories (nullable). */
        public readonly ?int    $categoryId = null,
        /** Raw catid/category string from the registry row (pipe-delimited or int). */
        public readonly string  $catid = '',
        /**
         * Lifecycle status from lstr_listing_lifecycle: null (no row — not
         * archived), 'closed', or 'adopted_out'. Never populated by fromRow()
         * since it requires a separate lookup/join; callers that need it use
         * withLifecycle() after a batch lookup (see ListingLifecycleRepo).
         */
        public readonly ?string $lifecycle = null,
    ) {}

    /**
     * The subject, or the title when the subject is blank, for a page that must
     * always name the listing (the Stats page's {listing_subject_or_title}).
     *
     * Luster asks for a subject when a listing is saved, but one brought in by an
     * import, or kept as it was during one, can still be blank. This fills the gap
     * when the page is drawn and never changes what's saved. Fanatically showed
     * the title the same way, so its {subject} translates to this.
     */
    public function subjectOrTitle(): string
    {
        return trim($this->subject) !== '' ? $this->subject : $this->title;
    }

    /**
     * Returns a clone of this Listing with $lifecycle applied. Used by
     * callers that batch-fetch lstr_listing_lifecycle status separately
     * from the main listing query (mirrors the MemberStatsService pattern).
     */
    public function withLifecycle(?string $lifecycle): self
    {
        return new self(
            id:             $this->id,
            title:          $this->title,
            listingtype:    $this->listingtype,
            category:       $this->category,
            subject:        $this->subject,
            url:            $this->url,
            dbprefix:       $this->dbprefix,
            email:          $this->email,
            additionalInfo: $this->additionalInfo,
            upcoming:       $this->upcoming,
            trouble:        $this->trouble,
            joined:         $this->joined,
            opened:         $this->opened,
            categoryId:     $this->categoryId,
            catid:          $this->catid,
            lifecycle:      $lifecycle,
        );
    }

    /**
     * Hydrates a Listing from a PDO FETCH_ASSOC row.
     *
     * Works with both the standard enth_fanlistings layout and the
     * unprefixed Enthusiast 3 'owned' table layout.
     */
    public static function fromRow(array $row): self
    {
        // Primary key: listingid (owned) or id (enth_fanlistings)
        $id = (int) ($row['listingid'] ?? $row['id'] ?? 0);

        // Display title: title (owned) or name (enth_fanlistings)
        $title = (string) ($row['title'] ?? $row['name'] ?? '');

        // Member table reference: dbtable (owned) or dbprefix (enth_fanlistings)
        $dbprefix = (string) ($row['dbtable'] ?? $row['dbprefix'] ?? '');

        // Additional field definitions: additional (owned) or additional_info (enth_)
        $additionalInfo = (string) ($row['additional'] ?? $row['additional_info'] ?? '');

        // Status:
        //   owned uses status int: 2=active, 1=upcoming, 0=inactive
        //   enth_fanlistings uses separate upcoming/trouble bool columns
        if (array_key_exists('status', $row)) {
            $status   = (int) $row['status'];
            $upcoming = ($status === 1);
            $trouble  = ($status === 0);
        } else {
            $upcoming = (bool) ($row['upcoming'] ?? false);
            $trouble  = (bool) ($row['trouble']  ?? false);
        }

        // Category: catid (owned, stored as |N|N2| pipe format) or category (enth_, int)
        $catRaw   = $row['category'] ?? $row['catid'] ?? '0';
        $category = self::parseCategoryId((string) $catRaw);

        $joinedRaw = $row['joined'] ?? $row['opened'] ?? $row['since'] ?? null;

        return new self(
            id:             $id,
            title:          $title,
            listingtype:    (string) ($row['listingtype'] ?? 'listing'),
            category:       $category,
            subject:        (string) ($row['subject']     ?? ''),
            url:            (string) ($row['url']         ?? ''),
            dbprefix:       $dbprefix,
            email:          (string) ($row['email']       ?? ''),
            additionalInfo: $additionalInfo,
            upcoming:       $upcoming,
            trouble:        $trouble,
            joined:         $joinedRaw !== null ? (string) $joinedRaw : null,
            opened:         $joinedRaw !== null ? (string) $joinedRaw : null,
            categoryId:     isset($row['category_id']) && $row['category_id'] !== null
                                ? (int) $row['category_id']
                                : null,
            catid:          (string) $catRaw,
        );
    }

    // -----------------------------------------------------------------------

    /**
     * Extracts the first numeric category ID from either an integer or the
     * pipe-delimited |N|N2| format used by Enthusiast 3's 'owned' table.
     */
    private static function parseCategoryId(string $raw): int
    {
        if (is_numeric($raw)) {
            return (int) $raw;
        }

        // Pipe-delimited: |8| or |8|31| — take first ID
        if (preg_match('/\|(\d+)\|/', $raw, $m)) {
            return (int) $m[1];
        }

        return 0;
    }
}
