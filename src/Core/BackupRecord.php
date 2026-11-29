<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The record of the last checked backup of each kind Luster made (kept in
 lstr_site_settings), and which of them counts before an import.
*/

declare(strict_types=1);

namespace Luster\Core;

use Luster\Repositories\SiteSettingsRepo;

/**
 * When Luster last made a backup of each kind (BackupService::PROFILES) and how big it
 * was. createZip() only hands a backup over once it has checked it, so every backup
 * noted here checked out. One site setting per kind, `backup_checked_<kind>`, holding
 * {"at": unix time, "bytes": the ZIP's size}.
 *
 * Which one counts before an import (the import wizard's Run, S3): one made in the
 * last 24 hours whose kind covers what the import needs (ImportBackup). A complete
 * backup covers every import; a database-only one and the updater's rollback backup
 * (no uploads) cover only an import that can't replace or delete a file that's
 * already there.
 */
final class BackupRecord
{
    /** How long a backup counts for, before an import. */
    public const COUNTS_FOR_SECONDS = 24 * 3600;

    private const KEY = 'backup_checked_';

    public function __construct(private readonly SiteSettingsRepo $settings) {}

    /**
     * Notes a backup Luster has just made and checked. Never stops the backup: one
     * that can't be noted only means the import wizard asks for a backup again.
     *
     * @return bool whether it was noted
     */
    public function note(string $profile, string $zipPath, int $at): bool
    {
        try {
            self::assertProfile($profile);
            $bytes = filesize($zipPath);
            $this->settings->setStrict(self::KEY . $profile, json_encode(
                ['at' => $at, 'bytes' => $bytes === false ? 0 : $bytes],
                JSON_THROW_ON_ERROR
            ));
            return true;
        } catch (\Throwable $e) {
            error_log('[Luster] A ' . $profile . ' backup was made, but Luster couldn\'t note it: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Every kind Luster has noted a backup of, newest note per kind. A note that isn't
     * one Luster wrote is left out.
     *
     * @return array<string, array{at:int, bytes:int}>
     * @throws \PDOException when the record can't be read
     */
    public function made(): array
    {
        $made = [];
        foreach (BackupService::PROFILES as $profile) {
            $raw = $this->settings->getStrict(self::KEY . $profile);
            if ($raw === null) {
                continue;
            }
            $entry = json_decode($raw, true);
            if (is_array($entry) && is_int($entry['at'] ?? null) && $entry['at'] > 0
                && is_int($entry['bytes'] ?? null) && $entry['bytes'] >= 0) {
                $made[$profile] = ['at' => $entry['at'], 'bytes' => $entry['bytes']];
            }
        }
        return $made;
    }

    /**
     * The newest backup that counts for an import needing $needed: made in the 24
     * hours up to $now, of a kind that covers it. A note from later than $now (the
     * clock moved back) doesn't count: Luster can't tell when that backup was made.
     *
     * @param array<string, array{at:int, bytes:int}> $made what made() gave
     * @return array{profile:string, at:int, bytes:int}|null
     */
    public static function counting(array $made, string $needed, int $now): ?array
    {
        $best = null;
        foreach ($made as $profile => $entry) {
            $age = $now - $entry['at'];
            if (!self::covers($profile, $needed) || $age < 0 || $age > self::COUNTS_FOR_SECONDS) {
                continue;
            }
            if ($best === null || $entry['at'] > $best['at']) {
                $best = ['profile' => $profile, 'at' => $entry['at'], 'bytes' => $entry['bytes']];
            }
        }
        return $best;
    }

    /** Whether a backup of kind $made covers an import that needs kind $needed. */
    public static function covers(string $made, string $needed): bool
    {
        return $made === 'complete' || ($needed === 'database' && in_array($made, BackupService::PROFILES, true));
    }

    private static function assertProfile(string $profile): void
    {
        if (!in_array($profile, BackupService::PROFILES, true)) {
            throw new \InvalidArgumentException("Unknown backup profile '{$profile}'.");
        }
    }
}
