<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Addon entry point for the Wishlist. Implements AddonInterface to create
 the lstr_wishlist table and register the admin routes. The Wishlist lets
 the site owner maintain a categorised list of fanlistings they would
 like to open, with type grouping (Wanted, Top Wanted, Granted) and a
 public embed for display on any page.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist;

use Luster\Addons\Wishlist\Controllers\WatcherController;
use Luster\Addons\Wishlist\Controllers\WishlistAdminController;
use Luster\Core\AddonInterface;
use Luster\Core\Router;
use Luster\Repositories\ImportRecordRepo;
use PDO;

/**
 * Wishlist add-on.
 *
 * A collective wishlist of fanlistings the site owner would like to open.
 * Entries can be categorised by type (Wanted, Top Wanted, Granted, Upcoming)
 * and embedded on any page via the public embed file.
 */
final class WishlistAddon implements AddonInterface
{
    /** Returns the unique string key used in lstr_addons and class discovery. */
    public function getKey(): string
    {
        return 'Wishlist';
    }

    /** Returns the human-readable add-on name shown in the admin nav and Manage Add-ons page. */
    public function getName(): string
    {
        return 'Wishlist';
    }

    /** Returns the description shown on the add-on card in the admin panel. */
    public function getDescription(): string
    {
        return 'Enables a wishlist for listings you would like to own some day. Adds a collective-side wishlist and an admin panel for managing entries. Entries can be public or private.';
    }

    /**
     * Creates lstr_wishlist and the Watcher's two tables (Migration 120 makes the
     * same two for an add-on that was already enabled).
     */
    public function install(PDO $pdo): void
    {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `lstr_wishlist` (
                `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `subject`     VARCHAR(255) NOT NULL DEFAULT '',
                `url`         VARCHAR(255) NOT NULL DEFAULT '',
                `image`       VARCHAR(255) NULL,
                `category`    VARCHAR(500) NOT NULL DEFAULT '',
                `type`        ENUM('wanted','top','granted') NOT NULL DEFAULT 'wanted',
                `description` TEXT NULL,
                `added_at`    DATE NULL,
                `sort_order`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `active`      TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                INDEX `idx_lstr_wishlist_type` (`type`),
                INDEX `idx_lstr_wishlist_sort` (`sort_order`, `id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // The Wishlist Watcher: which wishes match which network update mentions, and
        // the names an owner told it a wish also goes by (or never does).
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `lstr_wishlist_watch_matches` (
                `id`            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
                `wishlist_id`   INT UNSIGNED  NOT NULL,
                `mention_id`    INT UNSIGNED  NOT NULL,
                `kind`          VARCHAR(16)   NOT NULL,
                `found_at`      INT UNSIGNED  NOT NULL,
                `found_by`      VARCHAR(16)   NOT NULL,
                `seen_at`       INT UNSIGNED  NULL,
                `dismissed_at`  INT UNSIGNED  NULL,
                `email_state`   VARCHAR(16)   NOT NULL DEFAULT 'not_needed',
                `cancel_reason` VARCHAR(16)   NOT NULL DEFAULT '',
                `emailed_at`    INT UNSIGNED  NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_lstr_wwm_match` (`wishlist_id`, `mention_id`),
                INDEX `idx_lstr_wwm_mention` (`mention_id`),
                INDEX `idx_lstr_wwm_email` (`email_state`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `lstr_wishlist_watch_names` (
                `id`          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
                `wishlist_id` INT UNSIGNED  NOT NULL,
                `name`        VARCHAR(255)  NOT NULL,
                `name_hash`   CHAR(64)      NOT NULL,
                `kind`        VARCHAR(16)   NOT NULL,
                `created_at`  INT UNSIGNED  NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_lstr_wwn_name` (`wishlist_id`, `kind`, `name_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /**
     * Drops the Watcher's two tables, then lstr_wishlist. Wishes' import records go
     * first: a reinstalled table starts its IDs again, and its new wish #1 must never
     * look like an old import's #1. If they can't be removed, nothing is dropped; if a
     * table can't be dropped, they're put back. The network update tables are
     * Luster's own and stay.
     */
    public function uninstall(PDO $pdo): void
    {
        (new ImportRecordRepo($pdo))->dropWithRecords(ImportRecordRepo::WISHLIST, static function () use ($pdo): int|false {
            foreach (['lstr_wishlist_watch_matches', 'lstr_wishlist_watch_names', 'lstr_wishlist'] as $table) {
                if ($pdo->exec("DROP TABLE IF EXISTS `{$table}`") === false) {
                    return false;
                }
            }

            return 0;
        });
    }

    /** Registers admin (/admin/wishlist/*) routes. No public routes — output is embed-only. */
    public function registerRoutes(Router $router, string $context): void
    {
        if ($context !== 'admin') {
            return;
        }

        $router->get('/admin/wishlist',                  WishlistAdminController::class, 'index');
        $router->get('/admin/wishlist/add',              WishlistAdminController::class, 'add');
        $router->post('/admin/wishlist/add',             WishlistAdminController::class, 'add');
        $router->get('/admin/wishlist/settings',         WishlistAdminController::class, 'settings');
        $router->post('/admin/wishlist/settings',        WishlistAdminController::class, 'settings');
        $router->post('/admin/wishlist/bulk',            WishlistAdminController::class, 'bulk');
        $router->get('/admin/wishlist/{id}/edit',        WishlistAdminController::class, 'edit');
        $router->post('/admin/wishlist/{id}/edit',       WishlistAdminController::class, 'edit');
        $router->post('/admin/wishlist/{id}/delete',       WishlistAdminController::class, 'delete');
        $router->post('/admin/wishlist/{id}/delete-image', WishlistAdminController::class, 'deleteImage');
        $router->post('/admin/wishlist/{id}/toggle',       WishlistAdminController::class, 'toggle');
        $router->post('/admin/wishlist/reorder',         WishlistAdminController::class, 'reorder');

        // The Wishlist Watcher (it does nothing outside until it's switched on there).
        $router->get('/admin/wishlist/watcher',               WatcherController::class, 'index');
        $router->post('/admin/wishlist/watcher/check-now',    WatcherController::class, 'checkNow');
        $router->post('/admin/wishlist/watcher/settings',     WatcherController::class, 'settings');
        $router->post('/admin/wishlist/watcher/seen',         WatcherController::class, 'seen');
        $router->post('/admin/wishlist/watcher/all-seen',     WatcherController::class, 'allSeen');
        $router->post('/admin/wishlist/watcher/dismiss',      WatcherController::class, 'dismiss');
        $router->post('/admin/wishlist/watcher/this-is-it',   WatcherController::class, 'thisIsIt');
        $router->post('/admin/wishlist/watcher/not-this',     WatcherController::class, 'notThis');
    }
}
