<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Works out which Fanatically site an import came from. Every Fanatically site
 numbers its listings from 1, so without this, listing #1 from a second site
 would land in listing #1 from the first. Shared by the Fanatically importer
 (which saves its records under this ID) and the Fanatically bridge (which
 looks them up again).
*/

declare(strict_types=1);

namespace Luster\Import;

use PDO;
use RuntimeException;

/**
 * Source identity for Fanatically imports.
 *
 * Every Fanatically site gets a short "source key": the Source ID the admin
 * typed, or worked out from the site's own address (site_url in its settings
 * table) plus its table prefix, the same way ListingAdminSourceKey does it.
 * The address has to be a real web address first. normalizeUrl() isn't a
 * validator, and a saved 'https:///Moon' would otherwise become the key for
 * '/Moon', which any other site could share.
 *
 * Listing records are saved in lstr_listing_external_refs as
 * 'fanatically:<key>'. There's no shared row: a lookup without a key only
 * answers when every record agrees (FanaticallyBridgeResolver).
 */
final class FanaticallySourceKey
{
    /**
     * The source value earlier imports saved every Fanatically listing under,
     * whichever site it came from. Never written any more, only read when the
     * admin says earlier imports came from this site.
     */
    public const LEGACY_SOURCE = 'fanatically';

    /** Shown when the site has no address saved and no Source ID was typed. */
    public const NO_ADDRESS_MESSAGE = "This Fanatically site has no Installation URL saved, so Luster can't tell it apart "
        . 'from another one. Type a Source ID on the Options step.';

    /**
     * The scripts Fanatically's own imports marked a listing as coming from (its
     * listings' data_source), each with the start of the source its old numbers
     * are saved under (originSource()) and the name shown for it.
     *
     * @var array<string, array{prefix: string, name: string}>
     */
    public const ORIGIN_SCRIPTS = [
        'listing_admin' => ['prefix' => 'fn-la', 'name' => 'Listing Admin'],
        'enthusiast'    => ['prefix' => 'fn-enth', 'name' => 'Enthusiast'],
    ];

    /** How much of a saved address an error message shows. */
    private const SHOWN_ADDRESS_LENGTH = 80;

    /** The lstr_listing_external_refs.source value for one site's listings: at most 12 + 36 = 48 characters (column: 50). */
    public static function refSource(string $key): string
    {
        return self::LEGACY_SOURCE . ':' . $key;
    }

    /**
     * The lstr_listing_external_refs.source value for the old Listing Admin or
     * Enthusiast numbers of one site's listings ('fn-la:<key>', 'fn-enth:<key>'),
     * where external_id is the old number: at most 8 + 36 = 44 characters
     * (column: 50). Nothing reads these as Fanatically's own records, which all
     * start with 'fanatically'.
     *
     * @param string $script A key of ORIGIN_SCRIPTS
     * @throws \InvalidArgumentException For any other script.
     */
    public static function originSource(string $script, string $key): string
    {
        if (!isset(self::ORIGIN_SCRIPTS[$script])) {
            throw new \InvalidArgumentException("Fanatically doesn't mark listings as coming from '{$script}'.");
        }
        return self::ORIGIN_SCRIPTS[$script]['prefix'] . ':' . $key;
    }

    /** One code's lstr_codes.import_ref: at most 12 + 36 + 1 + 10 = 59 characters (column: 100). */
    public static function codeRef(string $key, int $codeId): string
    {
        return self::codeRefPrefix($key) . $codeId;
    }

    /**
     * One member's queued request's lstr_pending_updates.import_ref, by the member's
     * Fanatically ID: at most 59 characters (column: 100).
     */
    public static function requestRef(string $key, int $memberId): string
    {
        return self::refSource($key) . ':' . $memberId;
    }

    /** The start every code from one site shares in lstr_codes.import_ref ('fanatically:<key>:'). */
    public static function codeRefPrefix(string $key): string
    {
        return self::refSource($key) . ':';
    }

    /**
     * Picks the source key for an import.
     *
     * A typed Source ID wins, checked by the Listing Admin rule. Otherwise the
     * saved address has to be usable (isUsableAddress()), and the key is
     * worked out from it and the table prefix.
     *
     * @param  string $siteUrl    site_url from the Fanatically site's own settings table.
     * @param  string $realPrefix The real Fanatically prefix (ImportOptions::$fnTablePrefix),
     *                            never an uploaded dump's temporary prefix, so a live
     *                            connection and a dump of the same site get the same key.
     * @return array{key: ?string, origin: 'override'|'site_url'|'none'|'unusable'}
     *         key null for 'none' (no address) and 'unusable' (an address that isn't
     *         a web address): the importer then refuses.
     * @throws RuntimeException When a typed Source ID isn't valid.
     */
    public static function resolve(string $override, string $siteUrl, string $realPrefix): array
    {
        if ($override !== '') {
            if (!ListingAdminSourceKey::isValid($override)) {
                throw new RuntimeException(ListingAdminSourceKey::INVALID_ID_MESSAGE);
            }
            return ['key' => $override, 'origin' => 'override'];
        }

        if (trim($siteUrl) === '') {
            return ['key' => null, 'origin' => 'none'];
        }
        if (!self::isUsableAddress($siteUrl)) {
            return ['key' => null, 'origin' => 'unusable'];
        }

        return [
            'key'    => substr(sha1(ListingAdminSourceKey::normalizeUrl($siteUrl) . '|' . $realPrefix), 0, 12),
            'origin' => 'site_url',
        ];
    }

    /**
     * Whether an address can tell one site from another: http or https (any
     * capitals), and a host with no spaces in it.
     */
    public static function isUsableAddress(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = (string) ($parts['host'] ?? '');

        return ($scheme === 'http' || $scheme === 'https')
            && $host !== ''
            && preg_match('/\s/u', $host) !== 1;
    }

    /** Shown when the saved address isn't a web address Luster can use. The address isn't escaped here. */
    public static function unusableAddressMessage(string $siteUrl): string
    {
        $shown = trim($siteUrl);
        if (mb_strlen($shown, 'UTF-8') > self::SHOWN_ADDRESS_LENGTH) {
            $shown = mb_substr($shown, 0, self::SHOWN_ADDRESS_LENGTH, 'UTF-8') . '...';
        }

        return "This Fanatically site's Installation URL ({$shown}) isn't a web address Luster can use to tell it "
            . 'apart from another one. Type a Source ID on the Options step.';
    }

    /**
     * Source keys earlier Fanatically imports used, with how many listing
     * records and codes each has, shown on the Options step so an admin can
     * reuse one after a domain move.
     *
     * Only for showing the list: a failed read is skipped, so this never
     * decides which key an import uses.
     *
     * @return list<array{key: string, listings: int, codes: int}>
     */
    public static function knownSources(PDO $target): array
    {
        $prefix  = self::LEGACY_SOURCE . ':';
        $sources = [];

        try {
            $stmt = $target->prepare(
                'SELECT source, COUNT(*) AS listings
                   FROM lstr_listing_external_refs
                  WHERE source LIKE :pattern
                  GROUP BY source'
            );
            $stmt->execute(['pattern' => $prefix . '%']);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = substr((string) $row['source'], strlen($prefix));
                if (ListingAdminSourceKey::isValid($key)) {
                    $sources[$key] = ['key' => $key, 'listings' => (int) $row['listings'], 'codes' => 0];
                }
            }
        } catch (\Throwable) {
            // No listing records table yet.
        }

        try {
            // import_ref is "fanatically:<key>:<code id>".
            $stmt = $target->prepare('SELECT import_ref FROM lstr_codes WHERE import_ref LIKE :pattern');
            $stmt->execute(['pattern' => $prefix . '%']);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ref) {
                $key = explode(':', substr((string) $ref, strlen($prefix)), 2)[0];
                if (ListingAdminSourceKey::isValid($key)) {
                    $sources[$key] ??= ['key' => $key, 'listings' => 0, 'codes' => 0];
                    $sources[$key]['codes']++;
                }
            }
        } catch (\Throwable) {
            // lstr_codes has no import_ref column yet.
        }

        ksort($sources);
        return array_values($sources);
    }
}
