<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A number that goes up with every change to what the all-templates report reads
 (templates, emails, Join Rules, fields, listings, add-ons). A saved report counts only
 while it was built for the current number, so an edit can never hide behind a report
 built before it.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Core\Database;
use Luster\Repositories\SiteSettingsRepo;

/**
 * Every writer of what the report reads goes through one of these:
 *
 *  - withBump(): the write and the bump commit together, in the transaction already open
 *    or in one of its own, so a bump that fails undoes the write too;
 *  - aroundUnsafeWrite(): for a write that can't roll back (the listing registry, which can
 *    be MyISAM, and table structure, which MySQL commits on its own): a bump before it (no
 *    bump, no write) and another after it, whatever happens;
 *  - duringImport(): an import bumps once it holds its run lock and again when its run ends,
 *    however it ends; its unsafe writes are covered by that, and a rebuild never saves while
 *    the run lock is held (AllTemplatesReport).
 *
 * The number only ever goes up, one statement at a time, so two writes at once both count
 * and nothing ever clears it.
 */
final class TemplateCheckRevision
{
    /** The setting that holds the number (lstr_site_settings). */
    public const KEY = 'template_check_revision';

    /** How many imports are running in this request (duringImport()). */
    private static int $imports = 0;

    /** Savepoints named so far in this request, so each is new (withBump()). */
    private static int $savepoints = 0;

    /**
     * Whether the report reads this site setting: a Global listing template
     * (listing_default_...), a Collective template, or a Join Rules setting (rules_...).
     */
    public static function readsSetting(string $key): bool
    {
        return str_starts_with($key, 'listing_default_')
            || str_starts_with($key, 'rules_')
            || array_key_exists($key, SiteSettingsRepo::collectiveDefaults());
    }

    /** The current number; 0 before anything has moved it. */
    public static function current(Database $db): int
    {
        $stmt = $db->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key');
        $stmt->execute(['key' => self::KEY]);
        $value = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $value === false || $value === null ? 0 : (int) $value;
    }

    /**
     * Moves the number on by one, in one statement; a missing row is made, and when another
     * request makes it first, this bump counts on theirs.
     */
    public static function bump(Database $db): void
    {
        try {
            $update = $db->prepare(
                'UPDATE lstr_site_settings SET setting_value = COALESCE(CAST(setting_value AS UNSIGNED), 0) + 1 WHERE setting_key = :key'
            );
            $update->execute(['key' => self::KEY]);
        } catch (\PDOException $e) {
            // The saved report lives in the same table: without it, there's no report to go stale.
            if (!$db->tableExists('lstr_site_settings')) {
                return;
            }
            throw $e;
        }
        if ($update->rowCount() > 0) {
            return;
        }
        try {
            $db->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:key, :value)')->execute(['key' => self::KEY, 'value' => '1']);
        } catch (\PDOException $e) {
            $update->execute(['key' => self::KEY]);
            if ($update->rowCount() === 0) {
                throw $e;
            }
        }
    }

    /**
     * Runs a write and moves the number on, both or neither: inside the transaction already
     * open (they stand or fall with it), or in one of their own.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    public static function withBump(Database $db, callable $write): mixed
    {
        if ($db->pdo()->inTransaction()) {
            // A savepoint of their own: a bump that fails undoes the write here, even when
            // the caller goes on (a setter that swallows the error) and commits.
            $savepoint = 'lstr_template_check_' . (++self::$savepoints);
            $db->pdo()->exec('SAVEPOINT ' . $savepoint);
            try {
                $result = $write();
                self::bump($db);
            } catch (\Throwable $e) {
                $db->pdo()->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $db->pdo()->exec('RELEASE SAVEPOINT ' . $savepoint);
                throw $e;
            }
            $db->pdo()->exec('RELEASE SAVEPOINT ' . $savepoint);
            return $result;
        }

        $db->beginTransaction();
        try {
            $result = $write();
            self::bump($db);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->pdo()->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return $result;
    }

    /**
     * Runs a write that can't roll back: the number moves on before it (when that fails,
     * the write doesn't happen) and again after it, whether it went through or not. During
     * an import the import's own bumps cover it. Outside one it never runs inside an open
     * transaction, which couldn't undo it anyway.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     * @throws \LogicException inside an open transaction outside an import; $write hasn't run
     */
    public static function aroundUnsafeWrite(Database $db, callable $write): mixed
    {
        if (self::$imports > 0) {
            return $write();
        }
        if ($db->pdo()->inTransaction()) {
            throw new \LogicException('A write that can\'t roll back runs outside a transaction.');
        }

        self::bump($db);
        try {
            return $write();
        } finally {
            try {
                self::bump($db);
            } catch (\Throwable $e) {
                // The first bump already made any report saved before this write stale.
                error_log('[Luster] Template check revision: the bump after a write failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Runs an import (called once it holds its run lock, before its first write): the
     * number moves on before it and again when it ends, finished, stopped or failed.
     *
     * @template T
     * @param callable(): T $run
     * @return T
     */
    public static function duringImport(Database $db, callable $run): mixed
    {
        self::bump($db);
        self::$imports++;
        try {
            return $run();
        } finally {
            self::$imports--;
            try {
                self::bump($db);
            } catch (\Throwable $e) {
                // The first bump already made any report saved before the import stale, and
                // no rebuild saves while the import held its run lock.
                error_log('[Luster] Template check revision: the bump after an import failed: ' . $e->getMessage());
            }
        }
    }
}
