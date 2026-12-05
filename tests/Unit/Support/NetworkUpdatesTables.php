<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use Luster\Core\Database;

/**
 * The network update tables (Migration 120, with Migration 122's subject_spellings)
 * and lstr_site_settings on SQLite, for the Wishlist Watcher's tests, plus your own
 * listings' two tables (Migration 122). Same columns and unique keys as the MySQL ones.
 */
final class NetworkUpdatesTables
{
    public const DDL = <<<'SQL'
        CREATE TABLE lstr_site_settings (
            setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
            setting_value TEXT NULL
        );
        CREATE TABLE lstr_network_update_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            network VARCHAR(8) NOT NULL,
            post_id INTEGER NOT NULL,
            title VARCHAR(500) NOT NULL DEFAULT '',
            url VARCHAR(500) NOT NULL DEFAULT '',
            categories TEXT NULL,
            published_at INTEGER NOT NULL,
            first_read_at INTEGER NOT NULL,
            last_read_at INTEGER NOT NULL,
            read_hash CHAR(64) NOT NULL,
            UNIQUE (network, post_id)
        );
        CREATE TABLE lstr_network_update_mentions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_ref INTEGER NOT NULL,
            status VARCHAR(16) NOT NULL,
            subject VARCHAR(500) NOT NULL DEFAULT '',
            subject_norm VARCHAR(500) NOT NULL DEFAULT '',
            subject_hash CHAR(64) NOT NULL,
            link_url VARCHAR(1000) NOT NULL DEFAULT '',
            link_norm VARCHAR(1000) NOT NULL DEFAULT '',
            link_hash VARCHAR(64) NOT NULL DEFAULT '',
            group_label VARCHAR(255) NOT NULL DEFAULT '',
            group_norm VARCHAR(255) NOT NULL DEFAULT '',
            section VARCHAR(500) NOT NULL DEFAULT '',
            deadline DATE NULL,
            mention_key CHAR(64) NOT NULL,
            identity_key CHAR(64) NOT NULL,
            withdrawn_at INTEGER NULL,
            subject_spellings TEXT NULL,
            UNIQUE (post_ref, mention_key)
        );
        SQL;

    /** Your own listings at risk: Migration 122's two tables, on SQLite. */
    public const OWN_LISTINGS_DDL = <<<'SQL'
        CREATE TABLE lstr_own_listing_alerts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fanlisting_id INTEGER NOT NULL,
            network VARCHAR(8) NOT NULL,
            mention_id INTEGER NOT NULL,
            kind VARCHAR(16) NOT NULL,
            found_at INTEGER NOT NULL,
            found_by VARCHAR(16) NOT NULL,
            dismissed_at INTEGER NULL,
            email_state VARCHAR(16) NOT NULL DEFAULT 'not_needed',
            cancel_reason VARCHAR(16) NOT NULL DEFAULT '',
            emailed_at INTEGER NULL,
            email_tries INTEGER NOT NULL DEFAULT 0,
            email_last_try_at INTEGER NULL,
            UNIQUE (fanlisting_id, network, mention_id)
        );
        CREATE TABLE lstr_own_listing_not_mine (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fanlisting_id INTEGER NOT NULL,
            network VARCHAR(8) NOT NULL,
            context_key CHAR(64) NOT NULL,
            context_label VARCHAR(255) NOT NULL DEFAULT '',
            created_at INTEGER NOT NULL,
            UNIQUE (fanlisting_id, network, context_key)
        );
        SQL;

    /** The Wishlist and the Watcher's two tables, as WishlistAddon::install() makes them, on SQLite. */
    public const WISHLIST_DDL = <<<'SQL'
        CREATE TABLE lstr_wishlist (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            subject VARCHAR(255) NOT NULL DEFAULT '',
            url VARCHAR(255) NOT NULL DEFAULT '',
            image VARCHAR(255) NULL,
            category VARCHAR(500) NOT NULL DEFAULT '',
            type VARCHAR(10) NOT NULL DEFAULT 'wanted',
            description TEXT NULL,
            added_at DATE NULL,
            sort_order INTEGER NOT NULL DEFAULT 0,
            active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE lstr_wishlist_watch_matches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            wishlist_id INTEGER NOT NULL,
            mention_id INTEGER NOT NULL,
            kind VARCHAR(16) NOT NULL,
            found_at INTEGER NOT NULL,
            found_by VARCHAR(16) NOT NULL,
            seen_at INTEGER NULL,
            dismissed_at INTEGER NULL,
            email_state VARCHAR(16) NOT NULL DEFAULT 'not_needed',
            cancel_reason VARCHAR(16) NOT NULL DEFAULT '',
            emailed_at INTEGER NULL,
            UNIQUE (wishlist_id, mention_id)
        );
        CREATE TABLE lstr_wishlist_watch_names (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            wishlist_id INTEGER NOT NULL,
            name VARCHAR(255) NOT NULL,
            name_hash CHAR(64) NOT NULL,
            kind VARCHAR(16) NOT NULL,
            created_at INTEGER NOT NULL,
            UNIQUE (wishlist_id, kind, name_hash)
        );
        SQL;

    public static function make(): Database
    {
        return SqliteDatabase::make(self::DDL);
    }

    public static function makeWithWishlist(): Database
    {
        return SqliteDatabase::make(self::DDL . ';' . self::WISHLIST_DDL);
    }
}
